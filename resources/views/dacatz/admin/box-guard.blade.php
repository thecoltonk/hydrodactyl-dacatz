@extends('layouts.admin')

@section('title')
  Box guard
@endsection

@section('content-header')
  <h1>Box guard &amp; monitoring<small>Keep each machine from being overloaded, and hear about it on Discord when one runs hot.</small></h1>
  <ol class="breadcrumb">
    <li><a href="{{ route('admin.index') }}">Admin</a></li>
    <li><a href="{{ route('admin.dacatz.extensions') }}">Extensions</a></li>
    <li class="active">Box guard</li>
  </ol>
@endsection

@php
  $gb = fn ($mib) => rtrim(rtrim(number_format($mib / 1024, 1), '0'), '.');
  $cores = fn ($pct) => $pct === null ? '?' : rtrim(rtrim(number_format($pct / 100, 2), '0'), '.');
  $pct = fn ($v) => $v === null ? '–' : $v . '%';
@endphp

@section('content')
  @include('dacatz::admin.partials.mobile')
  <div class="row">
    <div class="col-xs-12">
      @unless($enabled)
        <div class="alert alert-warning">
          Box guard is switched off under <a href="{{ route('admin.dacatz.extensions') }}">Extensions</a>: nothing below is enforced or monitored until you turn it on.
        </div>
      @endunless

      <div class="box">
        <div class="box-header with-border"><h3 class="box-title">Machines</h3></div>
        <div class="box-body table-responsive no-padding">
          <table class="table table-hover dz-wrap">
            <thead>
              <tr>
                <th>Node</th>
                <th>Machine</th>
                <th>RAM committed / cap</th>
                <th>CPU committed / cap</th>
                <th>Now (host)</th>
                <th>Servers now</th>
              </tr>
            </thead>
            <tbody>
              @foreach($nodes as $row)
                @php($ramPct = $row['caps']['memory'] > 0 ? min(100, round(100 * $row['committed']['memory'] / $row['caps']['memory'])) : 100)
                <tr>
                  <td><a href="{{ route('admin.nodes.view', $row['node']->id) }}">{{ $row['node']->name }}</a></td>
                  <td>
                    {{ $gb($row['physical']['memory_mb']) }} GB, {{ $row['physical']['threads'] ?? '?' }} threads
                    <br><small class="text-muted">from {{ ['daemon' => 'Wings', 'override' => 'your override', 'node' => 'node settings (Wings unreachable)'][$row['physical']['source']] }}</small>
                  </td>
                  <td>
                    {{ $gb($row['committed']['memory']) }} / {{ $gb($row['caps']['memory']) }} GB
                    <div class="progress progress-xxs" style="margin: 4px 0 0;"><div class="progress-bar {{ $ramPct >= 90 ? 'progress-bar-danger' : 'progress-bar-success' }}" style="width: {{ $ramPct }}%"></div></div>
                  </td>
                  <td>{{ $cores($row['committed']['cpu']) }} / {{ $cores($row['caps']['cpu']) }} cores</td>
                  <td>
                    @if($row['latest'])
                      CPU {{ $pct($row['latest']['cpu_percent']) }}, RAM {{ $pct($row['latest']['ram_percent']) }}, steal {{ $pct($row['latest']['steal_percent']) }}
                      <br><small class="text-muted">{{ ['host' => '/proc on this machine', 'daemon' => 'Wings', 'servers' => 'sum of servers'][$row['latest']['source']] ?? '' }}, {{ \Carbon\Carbon::createFromTimestamp($row['latest']['t'])->diffForHumans() }}</small>
                    @else
                      <span class="text-muted">No samples yet</span>
                    @endif
                  </td>
                  <td>
                    @if($row['latest'])
                      {{ $row['latest']['running'] }} running, {{ $gb($row['latest']['servers_memory_mb']) }} GB RAM, {{ $row['latest']['servers_cpu_percent'] }}% CPU
                    @else
                      –
                    @endif
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
        <div class="box-footer">
          <small class="text-muted">
            <strong>Committed</strong> counts every server, except servers on a concurrent plan, which count only while running.
            RAM cap = machine RAM − reserve (no overcommit). CPU cap = threads × 100% × ratio.
          </small>
        </div>
      </div>

      <form action="{{ route('admin.dacatz.box-guard') }}" method="POST">
        <div class="box">
          <div class="box-header with-border"><h3 class="box-title">Allocation guard</h3></div>
          <div class="box-body">
            <p class="text-muted small">Checked on self-service create, resize (server-list pencil) and every start.</p>
            <div class="row">
              <div class="form-group col-md-4">
                <label class="control-label">RAM reserve (GB)</label>
                <input type="number" step="0.5" min="0" name="ram_reserve_gb" class="form-control" value="{{ old('ram_reserve_gb', $gb($settings->int('ram_reserve_mb'))) }}">
                <p class="text-muted small">Left for the OS, Wings and the panel. Servers can never use it.</p>
              </div>
              <div class="form-group col-md-4">
                <label class="control-label">CPU overcommit ratio</label>
                <input type="number" step="0.5" min="1" max="20" name="cpu_ratio" class="form-control" value="{{ old('cpu_ratio', $settings->number('cpu_ratio')) }}">
                <p class="text-muted small">3 = hand out up to 3× the machine's threads. CPU limits are caps, not reservations.</p>
              </div>
            </div>
          </div>
        </div>

        <div class="box">
          <div class="box-header with-border"><h3 class="box-title">Monitoring &amp; Discord alerts</h3></div>
          <div class="box-body">
            <p class="text-muted small">Sampled every minute. Wisard posts to the staff feed (Settings → Discord).</p>
            <div class="row">
              <div class="form-group col-md-3">
                <label class="control-label">Hot: host CPU ≥ (%)</label>
                <input type="number" name="hot_cpu_percent" class="form-control" value="{{ old('hot_cpu_percent', $settings->int('hot_cpu_percent')) }}">
              </div>
              <div class="form-group col-md-3">
                <label class="control-label">Hot: host RAM ≥ (%)</label>
                <input type="number" name="hot_ram_percent" class="form-control" value="{{ old('hot_ram_percent', $settings->int('hot_ram_percent')) }}">
              </div>
              <div class="form-group col-md-3">
                <label class="control-label">Hot: CPU steal ≥ (%)</label>
                <input type="number" name="hot_steal_percent" class="form-control" value="{{ old('hot_steal_percent', $settings->int('hot_steal_percent')) }}">
              </div>
              <div class="form-group col-md-3">
                <label class="control-label">…for at least (minutes)</label>
                <input type="number" name="hot_minutes" class="form-control" value="{{ old('hot_minutes', $settings->int('hot_minutes')) }}">
              </div>
            </div>
            <div class="row">
              <div class="form-group col-md-3">
                <label class="control-label">Server maxed: ≥ (% of its limit)</label>
                <input type="number" name="maxed_percent" class="form-control" value="{{ old('maxed_percent', $settings->int('maxed_percent')) }}">
              </div>
              <div class="form-group col-md-3">
                <label class="control-label">…for at least (minutes)</label>
                <input type="number" name="maxed_minutes" class="form-control" value="{{ old('maxed_minutes', $settings->int('maxed_minutes')) }}">
              </div>
              <div class="form-group col-md-3">
                <label class="control-label">Don't repeat an alert for (minutes)</label>
                <input type="number" name="alert_cooldown_minutes" class="form-control" value="{{ old('alert_cooldown_minutes', $settings->int('alert_cooldown_minutes')) }}">
              </div>
              <div class="form-group col-md-3">
                <label class="control-label">&nbsp;</label>
                <input type="hidden" name="dm_owners" value="0">
                <div class="checkbox checkbox-primary" style="margin-top: 0;">
                  <input type="checkbox" id="dz_dm_owners" name="dm_owners" value="1" @if($settings->dmOwners()) checked @endif>
                  <label for="dz_dm_owners">DM the owner when their server is maxed</label>
                </div>
                <input type="hidden" name="maxed_memory" value="0">
                <div class="checkbox checkbox-primary">
                  <input type="checkbox" id="dz_maxed_memory" name="maxed_memory" value="1" @if($settings->maxedMemory()) checked @endif>
                  <label for="dz_maxed_memory">Count RAM too (Java sits near its heap, so this is noisy)</label>
                </div>
              </div>
            </div>
          </div>
        </div>

        <div class="box">
          <div class="box-header with-border"><h3 class="box-title">Per-machine overrides</h3></div>
          <div class="box-body table-responsive no-padding">
            <table class="table dz-wrap">
              <thead>
                <tr>
                  <th>Node</th>
                  <th>Physical RAM (GB)</th>
                  <th>CPU threads</th>
                  <th>Panel runs on this machine</th>
                </tr>
              </thead>
              <tbody>
                @foreach($nodes as $row)
                  @php($id = $row['node']->id)
                  <tr>
                    <td>{{ $row['node']->name }}</td>
                    <td><input type="number" step="0.5" min="0" class="form-control input-sm" name="nodes[{{ $id }}][memory_gb]" value="{{ $row['override']['memory_mb'] ? $gb($row['override']['memory_mb']) : '' }}" placeholder="from Wings"></td>
                    <td><input type="number" step="1" min="0" class="form-control input-sm" name="nodes[{{ $id }}][threads]" value="{{ $row['override']['threads'] ?? '' }}" placeholder="from Wings"></td>
                    <td>
                      <input type="hidden" name="nodes[{{ $id }}][local_host]" value="0">
                      <div class="checkbox checkbox-primary" style="margin: 0;">
                        <input type="checkbox" id="dz_local_host_{{ $id }}" name="nodes[{{ $id }}][local_host]" value="1" @if($row['override']['local_host']) checked @endif>
                        <label for="dz_local_host_{{ $id }}"><small class="text-muted">reads host CPU, RAM and steal time from /proc</small></label>
                      </div>
                    </td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
          <div class="box-footer">
            <small class="text-muted">Leave blank to use what Wings reports. Steal time is only available for the machine the panel runs on.</small>
            {{ csrf_field() }}
            <button type="submit" name="_method" value="PATCH" class="btn btn-sm btn-primary pull-right">Save</button>
          </div>
        </div>
      </form>
    </div>
  </div>
@endsection
