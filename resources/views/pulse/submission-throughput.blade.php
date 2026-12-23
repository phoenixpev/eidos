<x-pulse::card :cols="$cols" :rows="$rows" :class="$class">
    <x-pulse::card-header name="Form Submission Throughput">
        <x-slot:details>
            <span>Per-form count, latency, and failure rate ({{ $this->periodForHumans() }})</span>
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
                        <x-pulse::th class="text-right">Completed</x-pulse::th>
                        <x-pulse::th class="text-right">Avg</x-pulse::th>
                        <x-pulse::th class="text-right">Max</x-pulse::th>
                        <x-pulse::th class="text-right">Failure Rate</x-pulse::th>
                    </tr>
                </x-pulse::thead>
                <tbody>
                    @foreach ($items as $item)
                        <tr wire:key="fb-submission-{{ $item['formKey'] }}">
                            <x-pulse::td class="fb-pulse-truncate">{{ $item['formKey'] }}</x-pulse::td>
                            <x-pulse::td numeric class="fb-pulse-num">{{ number_format($item['count']) }}</x-pulse::td>
                            <x-pulse::td numeric class="fb-pulse-num">{{ number_format($item['avgMs']) }} ms</x-pulse::td>
                            <x-pulse::td numeric class="fb-pulse-num">{{ number_format($item['maxMs']) }} ms</x-pulse::td>
                            <x-pulse::td numeric class="fb-pulse-num">{{ number_format($item['failureRate'], 1) }}%</x-pulse::td>
                        </tr>
                    @endforeach
                </tbody>
            </x-pulse::table>
        @endif
    </x-pulse::scroll>
</x-pulse::card>
