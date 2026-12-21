@php
    $kpiTotal = (int) ($stats['total'] ?? 0);
    $kpiSuccess = (int) ($stats['success'] ?? 0);
    $kpiFailed = (int) ($stats['failed'] ?? 0);
    $kpiRunning = (int) ($stats['running'] ?? 0);
    $kpiRate = $stats['successRate'] ?? null;
    $kpiActiveSched = (int) ($stats['activeSchedules'] ?? 0);
    $kpiTotalSched = (int) ($stats['totalSchedules'] ?? 0);
@endphp
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(135px,1fr));gap:8px;margin-bottom:12px" data-sem-kpi-strip>
    <div style="border:1px solid var(--sem-border);background:var(--sem-stripe);border-radius:7px;padding:8px 11px">
        <div class="sem-sub" style="margin:0;font-size:11px">Recent runs</div>
        <div style="font-size:18px;font-weight:700;line-height:1.25">{{ $kpiTotal }}</div>
    </div>
    <div style="border:1px solid var(--sem-border);background:var(--sem-stripe);border-radius:7px;padding:8px 11px">
        <div class="sem-sub" style="margin:0;font-size:11px">Success rate</div>
        <div style="font-size:18px;font-weight:700;line-height:1.25">
            @if($kpiRate !== null)
                {{ number_format((float) $kpiRate, 1) }}%
            @else
                —
            @endif
        </div>
    </div>
    <div style="border:1px solid var(--sem-border);background:var(--sem-stripe);border-radius:7px;padding:8px 11px">
        <div class="sem-sub" style="margin:0;font-size:11px">Failed</div>
        <div style="font-size:18px;font-weight:700;line-height:1.25;{{ $kpiFailed > 0 ? 'color:#b42318' : '' }}">{{ $kpiFailed }}</div>
    </div>
    <div style="border:1px solid var(--sem-border);background:var(--sem-stripe);border-radius:7px;padding:8px 11px">
        <div class="sem-sub" style="margin:0;font-size:11px">Running now</div>
        <div style="font-size:18px;font-weight:700;line-height:1.25;{{ $kpiRunning > 0 ? 'color:#146bad' : '' }}">{{ $kpiRunning }}</div>
    </div>
    <div style="border:1px solid var(--sem-border);background:var(--sem-stripe);border-radius:7px;padding:8px 11px">
        <div class="sem-sub" style="margin:0;font-size:11px">Active schedules</div>
        <div style="font-size:18px;font-weight:700;line-height:1.25">{{ $kpiActiveSched }} <span class="sem-sub" style="font-size:12px;font-weight:500">active of {{ $kpiTotalSched }}</span></div>
    </div>
</div>
