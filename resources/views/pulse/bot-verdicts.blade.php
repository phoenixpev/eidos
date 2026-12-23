<x-pulse::card :cols="$cols" :rows="$rows" :class="$class">
    <x-pulse::card-header name="Form Bot Verdicts">
        <x-slot:details>
            <span>Verdicts per detector and endpoint ({{ $this->periodForHumans() }})</span>
        </x-slot:details>
    </x-pulse::card-header>

    <x-pulse::scroll :expand="$expand" wire:poll.5s="">
        @if (empty($verdicts) && empty($buckets))
            <x-pulse::no-results />
        @else
            @if (! empty($verdicts))
                <x-pulse::table>
                    <x-pulse::thead>
                        <tr>
                            <x-pulse::th>Detector</x-pulse::th>
                            <x-pulse::th>Endpoint</x-pulse::th>
                            <x-pulse::th>Decision</x-pulse::th>
                            <x-pulse::th class="text-right">Count</x-pulse::th>
                        </tr>
                    </x-pulse::thead>
                    <tbody>
                        @foreach ($verdicts as $verdict)
                            <tr wire:key="fb-bot-{{ $verdict['detector'] }}-{{ $verdict['endpoint'] }}-{{ $verdict['decision'] }}">
                                <x-pulse::td class="fb-pulse-mono">{{ $verdict['detector'] }}</x-pulse::td>
                                <x-pulse::td class="fb-pulse-truncate">{{ $verdict['endpoint'] }}</x-pulse::td>
                                <x-pulse::td>{{ $verdict['decision'] }}</x-pulse::td>
                                <x-pulse::td numeric class="fb-pulse-num">{{ number_format($verdict['count']) }}</x-pulse::td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-pulse::table>
            @endif

            @if (! empty($buckets))
                <div class="fb-pulse-section">
                    <h4 class="fb-pulse-subheading">Score Distribution</h4>
                    <x-pulse::table>
                        <x-pulse::thead>
                            <tr>
                                <x-pulse::th>Detector</x-pulse::th>
                                <x-pulse::th>Bucket</x-pulse::th>
                                <x-pulse::th class="text-right">Count</x-pulse::th>
                            </tr>
                        </x-pulse::thead>
                        <tbody>
                            @foreach ($buckets as $bucket)
                                <tr wire:key="fb-bot-score-{{ $bucket['detector'] }}-{{ $bucket['bucket'] }}">
                                    <x-pulse::td class="fb-pulse-mono">{{ $bucket['detector'] }}</x-pulse::td>
                                    <x-pulse::td class="fb-pulse-mono">{{ $bucket['bucket'] }}</x-pulse::td>
                                    <x-pulse::td numeric class="fb-pulse-num">{{ number_format($bucket['count']) }}</x-pulse::td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-pulse::table>
                </div>
            @endif
        @endif
    </x-pulse::scroll>
</x-pulse::card>
