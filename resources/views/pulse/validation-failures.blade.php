<x-pulse::card :cols="$cols" :rows="$rows" :class="$class">
    <x-pulse::card-header name="Validation Failures">
        <x-slot:details>
            <span>Top 10 by rule ({{ $this->periodForHumans() }})</span>
        </x-slot:details>
    </x-pulse::card-header>

    <x-pulse::scroll :expand="$expand" wire:poll.5s="">
        @if (empty($items))
            <x-pulse::no-results />
        @else
            <x-pulse::table>
                <x-pulse::thead>
                    <tr>
                        <x-pulse::th>Form</x-pulse::th>
                        <x-pulse::th>Field</x-pulse::th>
                        <x-pulse::th>Rule</x-pulse::th>
                        <x-pulse::th class="text-right">Count</x-pulse::th>
                    </tr>
                </x-pulse::thead>
                <tbody>
                    @foreach ($items as $item)
                        <tr wire:key="fb-validation-{{ $item['formKey'] }}-{{ $item['field'] }}-{{ $item['rule'] }}">
                            <x-pulse::td class="fb-pulse-truncate">{{ $item['formKey'] }}</x-pulse::td>
                            <x-pulse::td class="fb-pulse-mono fb-pulse-truncate">{{ $item['field'] }}</x-pulse::td>
                            <x-pulse::td class="fb-pulse-mono">{{ $item['rule'] }}</x-pulse::td>
                            <x-pulse::td numeric class="fb-pulse-num">{{ number_format($item['count']) }}</x-pulse::td>
                        </tr>
                    @endforeach
                </tbody>
            </x-pulse::table>
        @endif
    </x-pulse::scroll>
</x-pulse::card>
