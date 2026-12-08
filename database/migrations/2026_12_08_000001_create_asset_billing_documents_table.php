<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * **Abgleich-Stand der Weiterberechnungs-Belege in easybill** (#1107).
 *
 * `asset_billing_runs` weiß nur, was das Modul angelegt hat — und nicht, was danach in easybill damit
 * passiert ist. Festschreiben, Versenden und Bezahlen geschehen dort (ADR 0021), die Rechnungsnummer
 * entsteht erst beim Festschreiben. Dazu kommen Rechnungen, die von Hand in easybill gestellt wurden
 * (Juli 2026, vor dem ersten Lauf): die kennt die Lauf-Tabelle gar nicht, und ohne sie stünde der
 * Monat in der Übersicht als „fehlt“ da.
 *
 * Diese Tabelle ist ein **Spiegel**, keine Quelle: sie wird nur per Knopf „Aus easybill abgleichen“
 * gefüllt (lesend, nie schreibend gegen easybill) und trägt den Zeitpunkt des Abgleichs. Bewusst
 * eine eigene Tabelle statt Spalten an den Läufen — die von Hand gestellten Rechnungen haben keinen Lauf.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('asset_billing_documents')) {
            return;
        }

        Schema::create('asset_billing_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained('asset_tenants')->cascadeOnDelete();
            $table->foreignId('billing_profile_id')->constrained('asset_billing_profiles')->cascadeOnDelete();

            // Der Lauf, aus dem der Beleg stammt — leer bei von Hand gestellten Rechnungen.
            $table->foreignId('billing_run_id')->nullable()->constrained('asset_billing_runs')->nullOnDelete();

            $table->unsignedBigInteger('easybill_document_id');

            // Abrechnungsmonat 'YYYY-MM' aus dem Leistungszeitraum (Rückfall: Belegdatum).
            $table->string('period', 7)->nullable();

            // Rechnungsnummer — erst nach dem Festschreiben vorhanden.
            $table->string('number', 64)->nullable();

            // draft | final | cancelled | deleted
            $table->string('state', 16);
            $table->boolean('is_sent')->default(false);

            $table->date('document_date')->nullable();
            $table->date('due_date')->nullable();
            $table->date('paid_at')->nullable();

            // Integer-Cent wie überall an der easybill-Schnittstelle.
            $table->bigInteger('amount_net_cents')->default(0);
            $table->bigInteger('amount_gross_cents')->default(0);
            $table->bigInteger('paid_amount_cents')->default(0);

            // Menge der Pauschal-Position (Artikelnummer des Profils), falls gefunden.
            $table->unsignedInteger('quantity')->nullable();

            // run | external
            $table->string('source', 16);

            $table->timestamp('checked_at')->nullable();
            $table->timestamps();

            // Upsert-Schlüssel: ohne Unique-Index legt MySQL beim Upsert still Dubletten an.
            $table->unique(['billing_profile_id', 'easybill_document_id'], 'asset_billing_documents_doc_unique');
            $table->index(['billing_profile_id', 'period'], 'asset_billing_documents_period_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_billing_documents');
    }
};
