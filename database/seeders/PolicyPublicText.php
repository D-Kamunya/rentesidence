<?php

namespace Database\Seeders;

/**
 * Drafting notes that reached the public policy pages (found by the user on live 2026-12-26):
 * "Effective date: [to be set on publication] … (draft — pending legal review)", "[Company Legal
 * Name]", "[registration no. / address]", "[Company address / Data Protection Officer contact]" and
 * an editor's note on the cookie policy. The cookie policy also said we don't use cookies for
 * advertising while the Meta Pixel runs on the public pages.
 *
 * The seeders write each policy once and then respect live edits, so fixing the drafts alone never
 * reaches a live site. tidy() replaces these EXACT fragments in a stored value; an admin-edited text
 * that no longer contains them is left alone. Once counsel gives the company's legal name,
 * registration and address, add them through Admin → Settings.
 */
final class PolicyPublicText
{
    /** @return array<string, string> exact stored fragment => public text */
    public static function replacements(string $app): array
    {
        $app = e($app);

        return [
            '<p><em>Effective date: [to be set on publication]. Version 1.0 (draft — pending legal review).</em></p>' => '',
            '<p><em>Effective date: [to be set on publication]. Version 1.0 (draft — pending legal / data-protection review).</em></p>' => '',
            ' operated by [Company Legal Name], a company registered in the Republic of Kenya [registration no. / address] (' => ' operated by ' . $app . ' (',
            ', operated by [Company Legal Name], a company registered in the Republic of Kenya [registration no. / registered address] (' => ', operated by ' . $app . ' (',
            ' or [Company address / Data Protection Officer contact]' => '',
            '<p>We keep this to the essentials — we do not use cookies to build advertising profiles or sell your data.</p>' => '<p>' . self::COOKIE_ESSENTIALS . '</p>',
            '<li><strong>Analytics</strong> — where enabled, limited, privacy-respecting usage measurement to help us understand and improve how the Platform is used. [Adjust or remove this line to match the analytics actually deployed.]</li>' => '<li>' . self::COOKIE_ADVERTISING . '</li>',
        ];
    }

    public const COOKIE_ESSENTIALS = 'We keep this to the essentials, and we never sell your data.';

    public const COOKIE_ADVERTISING = '<strong>Advertising measurement</strong> — on our public pages (such as the home page, the sign-up and sign-in pages and the blog) we use the Meta (Facebook) Pixel to see whether our adverts lead people to sign up. Meta may set its own cookies for this, under Meta\'s own privacy and cookie policies. It is not used inside your account\'s dashboard, and never on a page whose link is private to you, such as a payment link or a password-reset link.';

    public static function tidy(string $html, string $app): string
    {
        return strtr($html, self::replacements($app));
    }

    /** Tidy the stored value of each option, if it holds any of the fragments. */
    public static function tidyStored(array $optionKeys, string $app): void
    {
        foreach ($optionKeys as $key) {
            $stored = (string) getOption($key);
            if ($stored === '') {
                continue;
            }
            $clean = self::tidy($stored, $app);
            if ($clean !== $stored) {
                setOption($key, $clean);
            }
        }
    }
}
