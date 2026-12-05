<div class="row">
    <div class="col-md-12">
        <div class="panel panel-default">
            <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
                <strong><i class="fa fa-cogs"></i> Semaphore Automation</strong>
                <a href="{{ route('device.semaphore', ['device' => $device->device_id]) }}" class="btn btn-default btn-xs">Open Automation tab</a>
            </div>
            <div class="panel-body" style="padding:10px 15px;font-size:12px">
                @if(($runningCount ?? 0) > 0)
                    <span class="label label-info" style="margin-right:6px">{{ $runningCount }} running now</span>
                @endif
                @if($lastTask !== null)
                    Last job: <strong>{{ $lastTask['template_name'] }}</strong>
                    (<code>#{{ $lastTask['id'] }}</code>) —
                    <span class="label {{ ($lastTask['status'] ?? '') === 'success' ? 'label-success' : (in_array($lastTask['status'] ?? '', ['running', 'waiting'], true) ? 'label-info' : 'label-danger') }}">
                        {{ $lastTask['status'] }}
                    </span>
                    @if(!empty($lastTask['created']))
                        <span class="text-muted" style="margin-left:6px">{{ str_replace(['T', 'Z'], [' ', ' UTC'], substr((string) $lastTask['created'], 0, 19)) }}</span>
                    @endif
                @else
                    <span class="text-muted">No recent Semaphore jobs recorded for this device.</span>
                @endif
            </div>
        </div>
    </div>
</div>
