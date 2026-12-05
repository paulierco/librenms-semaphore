@php
    $eventRows = $events ?? [];
@endphp
<div data-sem-history-pane="events" hidden>
    @if(count($eventRows) === 0)
        <p class="text-muted" style="margin:12px 0 2px">No recent project activity events returned by Semaphore.</p>
    @else
        <div class="table-responsive">
            <table class="sem-table">
                <thead>
                    <tr>
                        <th>Created</th>
                        <th>User</th>
                        <th>Object</th>
                        <th style="text-align:left">Description</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($eventRows as $ev)
                        <tr>
                            <td class="text-nowrap">{{ ($ev['created'] ?? '') !== '' ? str_replace(['T', 'Z'], [' ', ' UTC'], substr((string) $ev['created'], 0, 19)) : '—' }}</td>
                            <td><code>{{ ($ev['username'] ?? '') !== '' ? $ev['username'] : 'system' }}</code></td>
                            <td>
                                @if(($ev['object_type'] ?? '') !== '')
                                    <span class="sem-badge sem-badge-muted">{{ $ev['object_type'] }}@if((int) ($ev['object_id'] ?? 0) > 0) #{{ $ev['object_id'] }}@endif</span>
                                @else
                                    —
                                @endif
                            </td>
                            <td style="text-align:left;white-space:normal">{{ ($ev['description'] ?? '') !== '' ? $ev['description'] : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
