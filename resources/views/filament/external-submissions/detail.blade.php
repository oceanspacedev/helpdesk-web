{{-- Detail tiket sistem tujuan (sumber apa pun): ditarik langsung, tidak disimpan di helpdesk. --}}
@php
    $statusColor = fn (?string $code): string => match ($code) {
        'done' => 'success',
        'in_progress' => 'info',
        'cancelled' => 'danger',
        default => 'gray',
    };
    $muted = 'color: var(--gray-500); font-size: 0.875rem;';
    $list = 'display: flex; flex-direction: column; gap: 0.75rem; margin: 0; padding: 0; list-style: none;';
@endphp

<div style="display: flex; flex-direction: column; gap: 1rem;">
    <x-filament::section compact>
        <dl style="display: grid; grid-template-columns: max-content 1fr; gap: 0.5rem 1rem; margin: 0;">
            <dt style="{{ $muted }}">Kode referensi</dt>
            <dd style="margin: 0; font-weight: 500;">{{ $record['ref'] }}</dd>

            <dt style="{{ $muted }}">Unit tujuan</dt>
            <dd style="margin: 0;">{{ $unitName ?? '-' }}@if ($integrationName) <span style="{{ $muted }}">· {{ $integrationName }}</span>@endif</dd>

            <dt style="{{ $muted }}">Kategori</dt>
            <dd style="margin: 0;">{{ $record['category_name'] ?? $record['category_key'] ?? '-' }}</dd>

            <dt style="{{ $muted }}">Pemohon</dt>
            <dd style="margin: 0;">
                {{ $record['reporter_name'] ?? '-' }}
                @if (filled($record['reporter_department'] ?? null) || filled($record['reporter_business_entity'] ?? null))
                    <span style="{{ $muted }} display: block;">{{ collect([$record['reporter_department'] ?? null, $record['reporter_business_entity'] ?? null])->filter()->implode(' · ') }}</span>
                @endif
            </dd>

            @if (filled($record['priority'] ?? null))
                <dt style="{{ $muted }}">Prioritas</dt>
                <dd style="margin: 0;">{{ $record['priority'] }}</dd>
            @endif

            <dt style="{{ $muted }}">Diajukan</dt>
            <dd style="margin: 0;">{{ $createdAt ?? '-' }}</dd>

            <dt style="{{ $muted }}">Status</dt>
            <dd style="margin: 0; display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                <x-filament::badge :color="$statusColor(($snapshot['status_code'] ?? null) ?: ($record['status_code'] ?? null))">
                    {{ ($snapshot['status_label'] ?? null) ?: ($record['status_label'] ?? '-') }}
                </x-filament::badge>
                @if (! $snapshot && filled($record['progress'] ?? null))
                    <span style="{{ $muted }}">{{ (int) $record['progress'] }}%</span>
                @endif
                @if ($snapshot && $snapshot['updated_at'] !== '')
                    <span style="{{ $muted }}">diperbarui {{ $snapshot['updated_at'] }}</span>
                @endif
            </dd>
        </dl>

        @php($internalUrl = ($snapshot['url'] ?? null) ?: ($record['url'] ?? null))
        @if ($trackUrl || $internalUrl)
            <div style="display: flex; gap: 1rem; flex-wrap: wrap; margin-top: 1rem;">
                @if ($trackUrl)
                    <x-filament::link :href="$trackUrl" target="_blank" rel="noopener noreferrer" icon="heroicon-o-arrow-top-right-on-square">
                        Lacak progres
                    </x-filament::link>
                @endif
                @if ($internalUrl)
                    <x-filament::link :href="$internalUrl" target="_blank" rel="noopener noreferrer" icon="heroicon-o-arrow-top-right-on-square" color="gray">
                        Buka di sistem tujuan
                    </x-filament::link>
                @endif
            </div>
        @endif
    </x-filament::section>

    @if ($error)
        <x-filament::section compact icon="heroicon-o-exclamation-triangle" icon-color="warning" heading="Detail belum bisa dimuat">
            <p style="margin: 0;">{{ $error }}</p>
            <p style="{{ $muted }} margin: 0.5rem 0 0;">Status di atas adalah status terakhir yang tercatat. Coba buka lagi beberapa saat lagi.</p>
        </x-filament::section>
    @endif

    @if ($snapshot)
        @if ($snapshot['summary'] !== [])
            <x-filament::section compact heading="Ringkasan">
                <dl style="display: grid; grid-template-columns: max-content 1fr; gap: 0.5rem 1rem; margin: 0;">
                    @foreach ($snapshot['summary'] as $row)
                        <dt style="{{ $muted }}">{{ $row['label'] }}</dt>
                        <dd style="margin: 0; white-space: pre-line;">{{ $row['value'] }}</dd>
                    @endforeach
                </dl>
            </x-filament::section>
        @endif

        @if ($snapshot['items'] !== [])
            <x-filament::section compact heading="Item">
                <ul style="{{ $list }}">
                    @foreach ($snapshot['items'] as $item)
                        <li style="display: flex; justify-content: space-between; gap: 1rem; flex-wrap: wrap;">
                            <span>
                                {{ $item['title'] ?: '-' }}
                                @if ($item['pic'] !== '')
                                    <span style="{{ $muted }} display: block;">PIC: {{ $item['pic'] }}</span>
                                @endif
                            </span>
                            @if ($item['status'] !== '')
                                <x-filament::badge color="gray">{{ $item['status'] }}</x-filament::badge>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif

        @if ($snapshot['timeline'] !== [])
            <x-filament::section compact heading="Riwayat">
                <ol style="{{ $list }}">
                    @foreach ($snapshot['timeline'] as $event)
                        <li>
                            <span style="font-weight: 500;">{{ $event['label'] ?: '-' }}</span>
                            @if ($event['at'] !== '')
                                <span style="{{ $muted }}">· {{ $event['at'] }}</span>
                            @endif
                            @if ($event['note'] !== '')
                                <span style="{{ $muted }} display: block; white-space: pre-line;">{{ $event['note'] }}</span>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </x-filament::section>
        @endif

        @if ($snapshot['comments'] !== [])
            <x-filament::section compact heading="Komentar">
                <ul style="{{ $list }}">
                    @foreach ($snapshot['comments'] as $comment)
                        <li>
                            <span style="font-weight: 500;">{{ $comment['author'] ?: 'Sistem tujuan' }}</span>
                            @if ($comment['at'] !== '')
                                <span style="{{ $muted }}">· {{ $comment['at'] }}</span>
                            @endif
                            <span style="display: block; white-space: pre-line;">{{ $comment['body'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif

        @if ($snapshot['files'] !== [])
            <x-filament::section compact heading="File">
                <ul style="{{ $list }}">
                    @foreach ($snapshot['files'] as $file)
                        <li>
                            @if ($file['url'])
                                <x-filament::link :href="$file['url']" target="_blank" rel="noopener noreferrer" icon="heroicon-o-document-arrow-down">
                                    {{ $file['name'] }}
                                </x-filament::link>
                            @else
                                {{ $file['name'] }}
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif

        @if ($snapshot['summary'] === [] && $snapshot['items'] === [] && $snapshot['timeline'] === [] && $snapshot['comments'] === [] && $snapshot['files'] === [])
            <p style="{{ $muted }} margin: 0;">Sistem tujuan belum mengirim rincian untuk pengajuan ini.</p>
        @endif
    @endif
</div>
