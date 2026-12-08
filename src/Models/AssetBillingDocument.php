<?php

namespace Platform\AssetManager\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Platform\AssetManager\Concerns\TenantScopable;

/**
 * Abgleich-Stand eines Weiterberechnungs-Belegs in easybill (#1107).
 *
 * Ein **Spiegel**, keine Quelle: gefüllt nur über {@see \Platform\AssetManager\Services\BillingOverviewService::reconcile()},
 * lesend gegen easybill. Was hier steht, war zum Zeitpunkt `checked_at` wahr — nicht notwendig jetzt.
 */
class AssetBillingDocument extends Model
{
    use TenantScopable;

    protected $table = 'asset_billing_documents';

    /** Entwurf in easybill — noch nicht festgeschrieben, ohne Rechnungsnummer. */
    public const STATE_DRAFT = 'draft';

    /** Festgeschrieben (hat eine Rechnungsnummer). */
    public const STATE_FINAL = 'final';

    /** Storniert (`cancel_id` gesetzt). */
    public const STATE_CANCELLED = 'cancelled';

    /** In easybill nicht mehr vorhanden (404 bzw. aus der Kundenliste verschwunden). */
    public const STATE_DELETED = 'deleted';

    /** Beleg stammt aus einem Rechnungslauf des Moduls. */
    public const SOURCE_RUN = 'run';

    /** Beleg wurde außerhalb des Moduls (von Hand) in easybill gestellt. */
    public const SOURCE_EXTERNAL = 'external';

    protected $fillable = [
        'team_id',
        'tenant_id',
        'billing_profile_id',
        'billing_run_id',
        'easybill_document_id',
        'period',
        'number',
        'state',
        'is_sent',
        'document_date',
        'due_date',
        'paid_at',
        'amount_net_cents',
        'amount_gross_cents',
        'paid_amount_cents',
        'quantity',
        'source',
        'checked_at',
    ];

    protected $casts = [
        'easybill_document_id' => 'integer',
        'is_sent'              => 'boolean',
        'document_date'        => 'date',
        'due_date'             => 'date',
        'paid_at'              => 'date',
        'amount_net_cents'     => 'integer',
        'amount_gross_cents'   => 'integer',
        'paid_amount_cents'    => 'integer',
        'quantity'             => 'integer',
        'checked_at'           => 'datetime',
    ];

    public function profile(): BelongsTo
    {
        return $this->belongsTo(AssetBillingProfile::class, 'billing_profile_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AssetBillingRun::class, 'billing_run_id');
    }

    /** Zählt der Beleg als gestellte Rechnung (nicht storniert, nicht gelöscht)? */
    public function isEffective(): bool
    {
        return in_array($this->state, [self::STATE_DRAFT, self::STATE_FINAL], true);
    }
}
