<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * One phone number, however it was typed. Kenya-first today (07XX / 01XX / 7XX / +254 / 254 all mean the
 * same line), the same rule the screening and pay-card services use; numbers in other formats are compared
 * digit for digit. KENYA ASSUMPTION: revisit with the first non-KE market (international-scope sitting).
 */
class PhoneNumber
{
    /** 07XX / 01XX / 7XXXXXXXX / +2547XX / 2547XX → 2547XXXXXXXX; anything else → its digits. */
    public static function canonical(?string $raw): string
    {
        $d = preg_replace('/\D/', '', (string) $raw);
        if ($d === '') {
            return '';
        }
        if (str_starts_with($d, '0')) {
            return '254' . substr($d, 1);
        }
        if (strlen($d) === 9 && (str_starts_with($d, '7') || str_starts_with($d, '1'))) {
            return '254' . $d;
        }

        return $d;
    }

    /**
     * The digit-only spellings of the same line (254712…, 0712…, 712…), always including the digits exactly
     * as typed: a non-Kenyan number with a leading 0 (e.g. 01951973806) canonicalises to 254… and would
     * otherwise never match how it's stored.
     */
    public static function digitVariants(?string $raw): array
    {
        $c = self::canonical($raw);
        if ($c === '') {
            return [];
        }
        $out = [$c, preg_replace('/\D/', '', (string) $raw)];
        if (preg_match('/^254(\d{9})$/', $c, $m)) {
            $out[] = '0' . $m[1];
            $out[] = $m[1];
        }

        return array_values(array_unique($out));
    }

    /** Plausible as a phone line: 9 to 15 digits once spaces and symbols are gone (E.164 caps at 15). */
    public static function plausible(?string $raw): bool
    {
        $c = self::canonical($raw);

        return strlen($c) >= 9 && strlen($c) <= 15;
    }

    /** SQL for a phone column with spaces, '+', '-' and brackets removed, so stored spellings compare as digits. */
    public static function strippedSql(string $column = 'contact_number'): string
    {
        return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, ' ', ''), '+', ''), '-', ''), '(', ''), ')', '')";
    }

    /**
     * Narrow a query to rows whose phone is this line, however either side is spelled. A blank or
     * digit-less value matches nothing (never "every row with no phone").
     *
     * @template T of \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder
     * @param  T  $query
     * @return T
     */
    public static function whereLine($query, ?string $raw, string $column = 'contact_number')
    {
        $variants = self::digitVariants($raw);

        return $variants
            ? $query->whereNotNull($column)->whereIn(DB::raw(self::strippedSql($column)), $variants)
            : $query->whereRaw('1 = 0');
    }

    /** Are these two spellings the same line? */
    public static function sameLine(?string $a, ?string $b): bool
    {
        $va = self::digitVariants($a);

        return $va !== [] && array_intersect($va, self::digitVariants($b)) !== [];
    }

    /**
     * Is this line already on an account (any role, deleted ones too, like the old unique rule)? Spaces,
     * '+', '-' and brackets in what's stored are ignored, so "0712 345 678" and "+254712345678" match.
     */
    public static function taken(?string $raw): bool
    {
        return self::clashes($raw);
    }

    /**
     * Would giving this account (or a new one, when $userId is null) this line put it on two accounts?
     * Keeping one's OWN line, in any spelling, never clashes, even where an old duplicate already shares
     * it: an untouched number must not block the rest of an edit.
     */
    public static function clashes(?string $raw, ?int $userId = null, ?string $current = null): bool
    {
        if (! self::digitVariants($raw)) {
            return false;
        }
        if ($userId && $current === null) {
            $current = DB::table('users')->where('id', $userId)->value('contact_number');
        }
        if ($current !== null && self::sameLine($raw, $current)) {
            return false;
        }

        return self::whereLine(DB::table('users'), $raw)->when($userId, fn ($q) => $q->where('id', '!=', $userId))->exists();
    }

    /** Does this look like a phone number rather than an email (digits, spaces, + - ( ) only, 9–15 digits)? */
    public static function looksLikePhone(?string $raw): bool
    {
        $raw = trim((string) $raw);

        return $raw !== '' && preg_match('/^[+\d\s()\-]+$/', $raw) === 1 && self::plausible($raw);
    }

    /**
     * The live (not deleted) accounts on this line, however it was typed or stored. Sign-in uses it so
     * "0712 345 678", "0712345678" and "+254712345678" all find the same account.
     *
     * @return int[]
     */
    public static function userIds(?string $raw): array
    {
        $variants = self::digitVariants($raw);
        if (! $variants) {
            return [];
        }
        return self::whereLine(DB::table('users')->whereNull('deleted_at'), $raw)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
