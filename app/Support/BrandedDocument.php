<?php

namespace App\Support;

/**
 * Every system-generated document (receipt, report export, agreement certificate, tax report)
 * carries the CS mark. dompdf can't reliably fetch remote/public assets, so PDFs embed it as
 * base64 (mirrors the pattern already proven in mail/pdf/rent-receipt.blade.php).
 */
final class BrandedDocument
{
    public static function logoBase64(): ?string
    {
        $path = public_path('assets/images/cs-icon.png');

        return is_file($path) ? 'data:image/png;base64,' . base64_encode(file_get_contents($path)) : null;
    }

    /**
     * The owner's own uploaded print logo (profile → print details), base64-embedded for dompdf.
     * Null when the owner never set one up — the caller falls back to logoBase64() (the CS mark),
     * same as the already-shipped tenant invoice print.
     */
    public static function ownerLogoBase64(int $ownerUserId): ?string
    {
        $owner = \App\Models\Owner::query()
            ->leftJoin('file_managers', 'owners.logo_id', '=', 'file_managers.id')
            ->where('owners.user_id', $ownerUserId)
            ->select(['owners.print_name', 'file_managers.folder_name', 'file_managers.file_name'])
            ->first();

        if (! $owner || ! $owner->print_name || ! $owner->folder_name || ! $owner->file_name) {
            return null;
        }

        $disk = \Illuminate\Support\Facades\Storage::disk(config('app.STORAGE_DRIVER'));
        $path = $owner->folder_name . '/' . $owner->file_name;

        if (! $disk->exists($path)) {
            return null;
        }

        $mime = $disk->mimeType($path) ?: 'image/png';

        return 'data:' . $mime . ';base64,' . base64_encode($disk->get($path));
    }
}
