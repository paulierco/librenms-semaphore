@php
    $kpiTotal = (int) ($stats['total'] ?? 0);
    $kpiSuccess = (int) ($stats['success'] ?? 0);
    $kpiFailed = (int) ($stats['failed'] ?? 0);
    $kpiRunning = (int) ($stats['running'] ?? 0);
    $kpiRate = $stats['successRate'] ?? null;
    $kpiActiveSched = (int) ($stats['activeSchedules'] ?? 0);
    $kpiTotalSched = (int) ($stats['totalSchedules'] ?? 0);
    $kpiRateClass = $kpiRate === null ? '' : ((float) $kpiRate >= 90 ? 'is-ok' : ((float) $kpiRate < 70 ? 'is-err' : ''));
@endphp
<div class="sem-kpis" data-sem-kpi-strip>
    <div class="sem-kpi">
        <div class="sem-kpi-label">Recent runs</div>
        <div class="sem-kpi-value">{{ $kpiTotal }}</div>
    </div>
    <div class="sem-kpi {{ $kpiRateClass }}">
        <div class="sem-kpi-label">Success rate</div>
        <div class="sem-kpi-value">
            @if($kpiRate !== null)
                {{ number_format((float) $kpiRate, 1) }}<span class="sem-kpi-unit">%</span>
            @else
                —
            @endif
        </div>
    </div>
    <div class="sem-kpi {{ $kpiFailed > 0 ? 'is-err' : '' }}">
        <div class="sem-kpi-label">Failed</div>
        <div class="sem-kpi-value">{{ $kpiFailed }}</div>
    </div>
    <div class="sem-kpi {{ $kpiRunning > 0 ? 'is-run' : '' }}">
        <div class="sem-kpi-label">Running now</div>
        <div class="sem-kpi-value">{{ $kpiRunning }}</div>
    </div>
    <div class="sem-kpi">
        <div class="sem-kpi-label">Schedules</div>
        <div class="sem-kpi-value">{{ $kpiActiveSched }} <span class="sem-kpi-unit">active of {{ $kpiTotalSched }}</span></div>
    </div>
</div>
