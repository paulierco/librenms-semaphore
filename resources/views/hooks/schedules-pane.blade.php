<div data-sem-history-pane="schedules" hidden>
    @if($canRun && count($templates) > 0)
        <details class="sem-adv-drawer" style="margin:10px 0 12px">
            <summary><i class="fa fa-plus"></i> New Semaphore schedule</summary>
            <form data-sem-create-sched-form style="margin-top:10px;padding-bottom:4px">
                <div class="sem-form-grid">
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-sched-name" style="display:block;font-size:11px">Schedule name</label>
                        <input id="sem-sched-name" name="name" type="text" required maxlength="100" class="form-control input-sm" placeholder="e.g. Nightly switch backup" style="width:200px">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-sched-tpl" style="display:block;font-size:11px">Template</label>
                        <select id="sem-sched-tpl" name="template_id" class="form-control input-sm" style="min-width:200px">
                            @foreach($templates as $tpl)
                                <option value="{{ $tpl['id'] }}">{{ $tpl['name'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-sched-preset" style="display:block;font-size:11px">Preset</label>
                        <select id="sem-sched-preset" class="form-control input-sm" data-sem-cron-preset>
                            <option value="0 2 * * *">Daily at 02:00</option>
                            <option value="0 3 * * 0">Weekly Sunday 03:00</option>
                            <option value="0 4 1 * *">Monthly 1st 04:00</option>
                            <option value="0 */6 * * *">Every 6 hours</option>
                            <option value="">Custom cron…</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-sched-cron" style="display:block;font-size:11px">Cron expression</label>
                        <input id="sem-sched-cron" name="cron" type="text" required maxlength="80" value="0 2 * * *" class="form-control input-sm" data-sem-cron-input style="width:140px">
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm" data-sem-create-sched-btn>Create schedule</button>
                </div>
                <div class="alert alert-danger" data-sem-sched-error hidden style="margin:8px 0 0;padding:6px 10px;font-size:12px"></div>
            </form>
        </details>
    @endif

    @if(count($schedules) === 0)
        <p class="text-muted" style="margin:12px 0 2px" data-sem-sched-empty>No Semaphore schedules configured for allowlisted templates in this project.</p>
    @endif

    <div class="table-responsive" @if(count($schedules) === 0) hidden @endif data-sem-sched-table-wrap>
        <table class="sem-table">
            <thead>
                <tr>
                    <th>Schedule</th>
                    <th>Template</th>
                    <th>Cron</th>
                    <th>State</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody data-sem-sched-tbody>
                @foreach($schedules as $sched)
                    <tr data-sem-sched-row="{{ $sched['id'] }}">
                        <td><strong>{{ $sched['name'] !== '' ? $sched['name'] : 'Schedule #'.$sched['id'] }}</strong></td>
                        <td>{{ $sched['template_name'] }}</td>
                        <td>
                            <code>{{ $sched['cron'] }}</code>
                            @if(!empty($sched['cron_summary']))
                                <div class="sem-sub">{{ $sched['cron_summary'] }}@if(!empty($sched['next_in'])) · next {{ $sched['next_in'] }}@endif</div>
                            @endif
                        </td>
                        <td>
                            <span class="sem-badge {{ !empty($sched['active']) ? 'sem-badge-ok' : 'sem-badge-warn' }}" data-sem-sched-badge="{{ $sched['id'] }}">
                                {{ !empty($sched['active']) ? 'Active' : 'Paused' }}
                            </span>
                        </td>
                        <td>
                            @if($canRun)
                                <button type="button" class="btn btn-default btn-xs"
                                        data-sem-toggle-sched="{{ $sched['id'] }}"
                                        data-sem-sched-active="{{ !empty($sched['active']) ? '1' : '0' }}">
                                    {{ !empty($sched['active']) ? 'Pause' : 'Resume' }}
                                </button>
                                <button type="button" class="btn btn-danger btn-xs"
                                        data-sem-delete-sched="{{ $sched['id'] }}"
                                        title="Delete schedule">Delete</button>
                            @else
                                <span class="text-muted">Read-only</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
