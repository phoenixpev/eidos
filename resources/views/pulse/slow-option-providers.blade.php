<x-pulse::card :cols="$cols" :rows="$rows" :class="$class">
    <x-pulse::card-header name="Slow Option Providers">
        <x-slot:details>
            <span>Top 10 by avg / max latency ({{ $this->periodForHumans() }})</span>
        </x-slot:details>
    </x-pulse::card-header>

    <x-pulse::scroll :expand="$expand" wire:poll.5s="">
        @if (empty($items))
            <x-pulse::no-results />
        @else
            <x-pulse::table>
                <x-pulse::thead>
                    <tr>
                        <x-pulse::th>Provider</x-pulse::th>
                        <x-pulse::th>Field</x-pulse::th>
                        <x-pulse::th class="text-right">Count</x-pulse::th>
                        <x-pulse::th class="text-right">Avg</x-pulse::th>
                        <x-pulse::th class="text-right">Max</x-pulse::th>
                    </tr>
                </x-pulse::thead>
                <tbody>
                    @foreach ($items as $item)
                        <tr wire:key="fb-provider-{{ $item['provider'] }}-{{ $item['target'] }}">
                            <x-pulse::td class="fb-pulse-mono">{{ $item['provider'] }}</x-pulse::td>
                            <x-pulse::td class="fb-pulse-truncate">{{ $item['target'] }}</x-pulse::td>
                            <x-pulse::td numeric class="fb-pulse-num">{{ number_format($item['count']) }}</x-pulse::td>
                            <x-pulse::td numeric class="fb-pulse-num">{{ number_format($item['avgMs']) }} ms</x-pulse::td>
                            <x-pulse::td numeric class="fb-pulse-num">{{ number_format($item['maxMs']) }} ms</x-pulse::td>
                        </tr>
                    @endforeach
                </tbody>
            </x-pulse::table>
        @endif
    </x-pulse::scroll>
</x-pulse::card>
