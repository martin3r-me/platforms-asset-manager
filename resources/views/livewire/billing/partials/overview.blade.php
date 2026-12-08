{{--
    Gestellte Rechnungen der Weiterberechnung (#1107) — profilübergreifend.

    Liest nur die Datenbank (Läufe + zuletzt abgeglichener easybill-Stand). easybill wird ausschließlich
    über den Knopf „Aus easybill abgleichen“ befragt, nur lesend — nie beim Rendern, nie je Zeile.
--}}
@php
    $eur = fn (?int $cents) => $cents === null ? '—' : number_format($cents / 100, 2, ',', '.') . ' €';
@endphp

<x-asset-manager-panel title="Gestellte Rechnungen" subtitle="Je Abrechnungsprofil und Monat: Läufe des Moduls und von Hand in easybill gestellte Rechnungen.">
    <x-slot name="actions">
        @if($canManage)
            <x-asset-manager-button variant="secondary" size="sm" wire:click="reconcileEasybill"
                                    wire:loading.attr="disabled" wire:target="reconcileEasybill"
                                    :disabled="! $gatewayAvailable">
                @svg('heroicon-o-arrow-path', 'w-3.5 h-3.5')
                <span wire:loading.remove wire:target="reconcileEasybill">Aus easybill abgleichen</span>
                <span wire:loading wire:target="reconcileEasybill">Gleiche ab …</span>
            </x-asset-manager-button>
        @endif
    </x-slot>

    <div class="space-y-3">
        <p class="text-xs text-[var(--am-text-secondary)]">
            @if($overview['checked_at'])
                Stand easybill: <strong class="text-[var(--am-text)]">{{ $overview['checked_at']->format('d.m.Y H:i') }}</strong>.
                Festschreiben, Versenden und Zahlungen passieren in easybill — was danach dort geschah, zeigt erst der nächste Abgleich.
            @else
                Noch nie mit easybill abgeglichen: zu sehen sind nur die Läufe des Moduls, ohne Rechnungsnummer und ohne
                von Hand gestellte Rechnungen.
                @if($canManage && $gatewayAvailable)
                    Einmal „Aus easybill abgleichen“ drücken.
                @endif
            @endif
            Der Abgleich liest nur — in easybill wird nichts verändert.
        </p>

        <div class="flex flex-wrap items-end gap-3">
            <label class="block">
                <span class="block text-[10px] uppercase tracking-wider text-[var(--am-text-muted)] mb-1">Profil</span>
                <x-asset-manager-select size="sm" wire:model.live="ovProfileId" class="w-56">
                    <option value="">Alle Profile</option>
                    @foreach($profiles as $profile)
                        <option value="{{ $profile->id }}">{{ $profile->name }}{{ $profile->active ? '' : ' (inaktiv)' }}</option>
                    @endforeach
                </x-asset-manager-select>
            </label>
            <label class="block">
                <span class="block text-[10px] uppercase tracking-wider text-[var(--am-text-muted)] mb-1">Monat</span>
                <x-asset-manager-select size="sm" wire:model.live="ovPeriod" class="w-48">
                    <option value="">Alle Monate</option>
                    @foreach($overview['periods'] as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-asset-manager-select>
            </label>
            <label class="block">
                <span class="block text-[10px] uppercase tracking-wider text-[var(--am-text-muted)] mb-1">Status</span>
                <x-asset-manager-select size="sm" wire:model.live="ovStatus" class="w-56">
                    <option value="">Alle</option>
                    <option value="billed">Gestellt (alle gültigen)</option>
                    @foreach($overviewStates as $key => $meta)
                        <option value="{{ $key }}">{{ $meta['label'] }}</option>
                    @endforeach
                </x-asset-manager-select>
            </label>
            @if($ovProfileId || $ovPeriod !== '' || $ovStatus !== '')
                <x-asset-manager-button variant="ghost" size="sm" wire:click="resetOverviewFilters">
                    Filter zurücksetzen
                </x-asset-manager-button>
            @endif
        </div>
    </div>
</x-asset-manager-panel>

{{-- ---- Abdeckung: Profil × Monat --------------------------------------------------------------- --}}
<x-asset-manager-panel title="Abdeckung" subtitle="Letzte 12 Monate. Klick auf einen Monat filtert die Liste darunter." bodyClass="p-0">
    @if($overview['profiles'] === [])
        <div class="p-8 text-center text-sm text-[var(--am-text-secondary)]">Kein Abrechnungsprofil vorhanden.</div>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-xs">
                <thead>
                    <tr class="border-b border-[color:var(--am-border)] text-[10px] uppercase tracking-wider text-[var(--am-text-muted)] font-semibold">
                        <th class="text-left px-4 py-3 bg-[var(--am-bg)] sticky left-0">Profil</th>
                        @foreach(array_reverse($overview['periods'], true) as $value => $label)
                            <th class="text-center px-2 py-3 bg-[var(--am-bg)] whitespace-nowrap">{{ \Illuminate\Support\Str::of($label)->substr(0, 3) }} {{ substr($value, 2, 2) }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-[color:var(--am-border)]">
                    @foreach($overview['profiles'] as $p)
                        <tr wire:key="cov-{{ $p['id'] }}">
                            <td class="px-4 py-2.5 sticky left-0 bg-[var(--am-surface)]">
                                <div class="font-medium text-[var(--am-text)]">{{ $p['name'] }}</div>
                                <div class="text-[10px] text-[var(--am-text-muted)]">
                                    {{ $p['customer'] ?: 'kein easybill-Kunde' }}
                                    @if($p['missing'] !== [])
                                        · <span class="text-red-700">{{ count($p['missing']) }} fehlt</span>
                                    @endif
                                </div>
                            </td>
                            @foreach(array_reverse($p['cells'], true) as $period => $cell)
                                <td class="px-1 py-2.5 text-center">
                                    <button type="button" wire:click="focusCell({{ $p['id'] }}, '{{ $period }}')"
                                            title="{{ $overview['periods'][$period] }}: {{ $cell['label'] }}{{ $cell['number'] ? ' (RE ' . $cell['number'] . ')' : '' }}{{ $cell['double'] ? ' — mehr als eine gültige Rechnung!' : '' }}"
                                            class="inline-flex">
                                        @if($cell['double'])
                                            <x-asset-manager-badge color="red" size="xs" icon="heroicon-o-exclamation-triangle">doppelt</x-asset-manager-badge>
                                        @elseif(in_array($cell['state'], ['none', 'open'], true))
                                            <span class="text-[var(--am-text-muted)]">—</span>
                                        @else
                                            <x-asset-manager-badge :color="$cell['color']" size="xs">{{ $cell['label'] }}</x-asset-manager-badge>
                                        @endif
                                    </button>
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-asset-manager-panel>

{{-- ---- Liste ------------------------------------------------------------------------------------- --}}
<x-asset-manager-panel title="Rechnungen und Läufe"
                       :subtitle="$overview['totals']['rows'] . ' Einträge · gestellt netto ' . $eur($overview['totals']['billed_net_cents'])"
                       bodyClass="p-0">
    @if($overview['rows'] === [])
        <div class="p-8 text-center text-sm text-[var(--am-text-secondary)]">Keine Einträge für diese Auswahl.</div>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-[color:var(--am-border)] text-xs uppercase tracking-wider text-[var(--am-text-muted)] font-semibold">
                        <th class="text-left px-4 py-3 bg-[var(--am-bg)]">Monat</th>
                        <th class="text-left px-4 py-3 bg-[var(--am-bg)]">Profil / Kunde</th>
                        <th class="text-right px-4 py-3 bg-[var(--am-bg)]">Menge</th>
                        <th class="text-right px-4 py-3 bg-[var(--am-bg)]">Netto</th>
                        <th class="text-left px-4 py-3 bg-[var(--am-bg)]">Status</th>
                        <th class="text-left px-4 py-3 bg-[var(--am-bg)]">Beleg</th>
                        <th class="text-left px-4 py-3 bg-[var(--am-bg)]">Herkunft</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[color:var(--am-border)]">
                    @foreach($overview['rows'] as $row)
                        <tr wire:key="ov-{{ $row['profile_id'] }}-{{ $row['run_id'] ?? 'x' }}-{{ $row['easybill_document_id'] ?? 'x' }}"
                            class="transition-colors hover:bg-[var(--am-bg)]">
                            <td class="px-4 py-2.5 text-[var(--am-text)] whitespace-nowrap">{{ $row['period_label'] }}</td>
                            <td class="px-4 py-2.5">
                                <div class="text-[var(--am-text)]">{{ $row['profile'] }}</div>
                                <div class="text-[10px] text-[var(--am-text-muted)]">{{ $row['customer'] ?: '—' }}</div>
                            </td>
                            <td class="px-4 py-2.5 text-right tabular-nums">{{ $row['quantity'] === null ? '—' : number_format($row['quantity'], 0, ',', '.') }}</td>
                            <td class="px-4 py-2.5 text-right font-semibold tabular-nums text-[var(--am-accent)]">{{ $eur($row['total_net_cents']) }}</td>
                            <td class="px-4 py-2.5">
                                <x-asset-manager-badge :color="$row['state_color']" size="xs">{{ $row['state_label'] }}</x-asset-manager-badge>
                                @if($row['paid_amount_cents'] > 0 && $row['state'] === 'partially_paid')
                                    <div class="text-[10px] text-[var(--am-text-muted)] mt-0.5">{{ $eur($row['paid_amount_cents']) }} von {{ $eur($row['amount_gross_cents']) }} brutto</div>
                                @elseif($row['paid_at'])
                                    <div class="text-[10px] text-[var(--am-text-muted)] mt-0.5">am {{ $row['paid_at']->format('d.m.Y') }}</div>
                                @elseif($row['due_date'] && in_array($row['state'], ['sent', 'final'], true))
                                    <div class="text-[10px] {{ $row['due_date']->isPast() ? 'text-red-700' : 'text-[var(--am-text-muted)]' }} mt-0.5">fällig {{ $row['due_date']->format('d.m.Y') }}</div>
                                @elseif($row['run_error'] && in_array($row['state'], ['failed', 'pending', 'discarded'], true))
                                    <div class="text-[10px] text-[var(--am-text-muted)] mt-0.5 max-w-xs truncate" title="{{ $row['run_error'] }}">{{ $row['run_error'] }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-xs">
                                @if($row['document_url'])
                                    <a href="{{ $row['document_url'] }}" target="_blank" rel="noopener" class="text-[var(--am-accent)] hover:underline">
                                        {{ $row['number'] ? 'RE ' . $row['number'] : '#' . $row['easybill_document_id'] }}
                                    </a>
                                    @if($row['document_date'])
                                        <div class="text-[10px] text-[var(--am-text-muted)]">vom {{ $row['document_date']->format('d.m.Y') }}</div>
                                    @endif
                                @else
                                    <span class="text-[var(--am-text-muted)]">—</span>
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-xs text-[var(--am-text-secondary)]">
                                @if($row['source'] === 'external')
                                    <span title="Von Hand in easybill gestellt — das Modul hat dafür keinen Lauf.">außerhalb des Moduls</span>
                                @else
                                    Lauf #{{ $row['run_id'] }}
                                    @if($row['created_at'])
                                        <div class="text-[10px] text-[var(--am-text-muted)]">{{ $row['created_at']->format('d.m.Y H:i') }}</div>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-asset-manager-panel>
