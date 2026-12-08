<?php

namespace Platform\AssetManager\Services;

/**
 * **Lesender** Blick ins Rechnungssystem (#1107) — getrennt von {@see BillingGateway}, das anlegt.
 *
 * Eigene Naht statt Erweiterung des Gateways: die Übersicht „was ist gestellt?“ braucht nur Lesen, und
 * ein Doppelgänger für die lokalen Prüfskripte soll nichts anlegen können müssen. Es gibt hier bewusst
 * keinen schreibenden Weg — auch kein Festschreiben, Versenden oder Löschen.
 */
interface BillingDocumentSource
{
    public function isAvailable(): bool;

    public function unavailableReason(): ?string;

    /**
     * Alle Rechnungen (Typ INVOICE) an diesen Kunden, in der Form des Zielsystems.
     *
     * @return list<array<string, mixed>>
     *
     * @throws \RuntimeException wenn die Liste nicht vollständig gelesen werden konnte. Eine halbe Liste
     *                           wäre gefährlich: aus ihr folgte, dass die fehlenden Belege gelöscht sind.
     */
    public function customerInvoices(int $customerId): array;

    /**
     * Ein einzelner Beleg. Dreiwertig wie {@see BillingGateway::documentExists()}:
     * Array = vorhanden, `false` = nachweislich weg (404), `null` = unbekannt (nie wie `false` behandeln).
     *
     * @return array<string, mixed>|false|null
     */
    public function document(int $documentId): array|false|null;

    /** Direktlink auf den Beleg im Zielsystem. */
    public function documentUrl(int $documentId): ?string;
}
