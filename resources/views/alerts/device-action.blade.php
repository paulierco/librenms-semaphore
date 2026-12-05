@php
    $semDeviceId = is_object($alert ?? null) ? (int) ($alert->device_id ?? 0) : (is_array($alert ?? null) ? (int) ($alert['device_id'] ?? 0) : 0);
    $semBase = rtrim((string) \LibreNMS\Config::get('base_url', ''), '/');
    $semLink = ($semDeviceId > 0 && preg_match('/\Ahttps?:\/\//i', $semBase))
        ? ($semBase.'/device/'.$semDeviceId.'/semaphore')
        : null;
@endphp
@if($semLink !== null)
    @if(!empty($html))
        <a href="{{ $semLink }}">Open Semaphore Automation</a><br>
    @else
        {{ "\n" }}Open Semaphore Automation: {!! $semLink !!}
    @endif
@endif
