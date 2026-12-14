<?php

namespace App\Services\Sharing;

use App\Models\CustomerStatement;
use App\Models\DemandLetter;
use App\Models\DocumentShare;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Services\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * G0-04: public links to documents, for WhatsApp, reminder emails, statements and Pay now.
 *
 * - The token is 32 random bytes (base64url, 43 characters). Only its SHA-256 hash is stored, so a
 *   database leak doesn't leak working links, and a link is shown once, when created.
 * - Every failure (unknown, expired, revoked, void document) looks the same to the visitor: 404.
 * - The tenant comes from the share row, never from the URL.
 * - Lifetime: tenant setting `sharing.link_days`, default 30, clamped to 7–90 (DG-5).
 * - DG-6: a link shows one document only: an invoice, a frozen Statement of Account (G3-02) or a Letter of Demand (G3-03).
 */
class DocumentShareService
{
    public const DEFAULT_DAYS = 30;

    public const MIN_DAYS = 7;

    public const MAX_DAYS = 90;

    public const TOKEN_PATTERN = '[A-Za-z0-9_-]{43}';

    /** Invoice statuses a link may be created for and shown in (paid stays viewable as "Paid"). */
    public const SHAREABLE_INVOICE_STATUSES = ['posted', 'partial', 'paid'];

    public static function lifetimeDays(?Tenant $tenant): int
    {
        $days = (int) data_get($tenant?->settings, 'sharing.link_days', self::DEFAULT_DAYS);

        return max(self::MIN_DAYS, min(self::MAX_DAYS, $days ?: self::DEFAULT_DAYS));
    }

    /**
     * @return array{share: DocumentShare, token: string, url: string}
     */
    public function create(Model $shareable, ?CarbonInterface $expiresAt = null): array
    {
        if (! $this->isShareable($shareable)) {
            throw new \InvalidArgumentException('This document cannot be shared.');
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $share = DocumentShare::create([
            'tenant_id' => $shareable->tenant_id,
            'shareable_type' => $shareable->getMorphClass(),
            'shareable_id' => $shareable->getKey(),
            'token_hash' => self::hash($token),
            'expires_at' => $expiresAt ?? now()->addDays(self::lifetimeDays(TenantContext::getTenant())),
            'created_by' => auth()->id(),
        ]);

        return ['share' => $share, 'token' => $token, 'url' => route('public.documents.show', $token)];
    }

    /**
     * The active share and its document for a token, or null. Runs without a tenant context; the
     * caller then works inside TenantContext::run($share->tenant).
     *
     * @return array{share: DocumentShare, document: Model}|null
     */
    public function resolve(string $token): ?array
    {
        if (! preg_match('/^'.self::TOKEN_PATTERN.'$/', $token)) {
            return null;
        }

        $share = DocumentShare::withoutGlobalScope('tenant')
            ->with('tenant')
            ->where('token_hash', self::hash($token))
            ->first();

        if (! $share || ! $share->isActive() || ! $share->tenant?->is_active) {
            return null;
        }

        $document = TenantContext::run($share->tenant, fn () => $share->shareable()->first());

        if (! $document || (int) $document->tenant_id !== (int) $share->tenant_id || ! $this->isShareable($document)) {
            return null;
        }

        return ['share' => $share, 'document' => $document];
    }

    public function revoke(DocumentShare $share): void
    {
        if ($share->revoked_at === null) {
            $share->update(['revoked_at' => now()]);
        }
    }

    /** Counts a customer's view. Views by members of the company itself are not counted. */
    public function recordView(DocumentShare $share): void
    {
        $user = auth()->user();
        if ($user && $user->tenants()->whereKey($share->tenant_id)->exists()) {
            return;
        }

        $now = now();
        DocumentShare::withoutGlobalScope('tenant')->whereKey($share->id)->update([
            'view_count' => \DB::raw('view_count + 1'),
            'first_viewed_at' => $share->first_viewed_at ?? $now,
            'last_viewed_at' => $now,
        ]);
    }

    public function isShareable(Model $document): bool
    {
        // G3-02: a statement snapshot is frozen, so it is always shareable (until the link expires).
        if ($document instanceof CustomerStatement) {
            return true;
        }
        // G3-03: a letter stays viewable once settled; withdrawing it kills its links.
        if ($document instanceof DemandLetter) {
            return $document->status !== DemandLetter::STATUS_WITHDRAWN;
        }

        return $document instanceof Invoice
            && in_array($document->status, self::SHAREABLE_INVOICE_STATUSES, true);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
