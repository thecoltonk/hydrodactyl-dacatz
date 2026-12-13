@extends('layouts.admin')

@section('title')
  Auto-sleep
@endsection

@section('content-header')
  <h1>Auto-sleep<small>Stop servers nobody is playing on, so their RAM and CPU go to someone else.</small></h1>
  <ol class="breadcrumb">
    <li><a href="{{ route('admin.index') }}">Admin</a></li>
    <li><a href="{{ route('admin.dacatz.extensions') }}">Extensions</a></li>
    <li class="active">Auto-sleep</li>
  </ol>
@endsection

@section('content')
  @include('dacatz::admin.partials.mobile')
  <div class="row">
    <div class="col-xs-12">
      <p><a href="{{ route('admin.dacatz.doorbell') }}" class="btn btn-sm btn-default"><i class="fa fa-bell"></i> Wake on join (doorbell)</a></p>

      @unless($enabled)
        <div class="alert alert-warning">
          Auto-sleep is switched off under <a href="{{ route('admin.dacatz.extensions') }}">Extensions</a>: no server is put to sleep until you turn it on.
        </div>
      @endunless

      <form action="{{ route('admin.dacatz.sleep') }}" method="POST">
        <div class="box">
          <div class="box-header with-border"><h3 class="box-title">Settings</h3></div>
          <div class="box-body">
            <p class="text-muted small">
              Checked every minute on Minecraft Java servers (player count via the Players feature's query client). A server sleeps once it has been
              running with 0 players for its time; if the player count can't be read, it's left alone. Plans set a default on each user's page
              (Server plan → Auto-sleep after); owners can follow the plan, always sleep or never sleep, per server. A sleeping server is simply
              stopped: on a concurrent plan it no longer counts against the plan. Wake it with Start in the panel or the link Wisard sends.
            </p>
            <div class="row">
              <div class="form-group col-md-3">
                <label class="control-label">Default minutes</label>
                <input type="number" min="1" name="default_minutes" class="form-control" value="{{ old('default_minutes', $settings->defaultMinutes()) }}">
                <p class="text-muted small">When a server opts in without picking a time and its plan has none.</p>
              </div>
              <div class="form-group col-md-3">
                <label class="control-label">Shortest owners can pick</label>
                <input type="number" min="1" name="min_minutes" class="form-control" value="{{ old('min_minutes', $settings->minMinutes()) }}">
              </div>
              <div class="col-md-6">
                <input type="hidden" name="notify_owner" value="0">
                <div class="checkbox checkbox-primary"><input type="checkbox" id="dz_notify_owner" name="notify_owner" value="1" @if($settings->notifyOwner()) checked @endif><label for="dz_notify_owner">DM the owner (Wisard) with a "Wake it" link</label></div>
                <input type="hidden" name="notify_feed" value="0">
                <div class="checkbox checkbox-primary"><input type="checkbox" id="dz_notify_feed" name="notify_feed" value="1" @if($settings->notifyFeed()) checked @endif><label for="dz_notify_feed">Also post to the staff feed</label></div>
                <p class="text-muted small">Wake links are signed, only start that one server (through the normal plan and box checks) and expire after 7 days.</p>
              </div>
            </div>
          </div>
          <div class="box-footer">
            {{ csrf_field() }}
            <button type="submit" name="_method" value="PATCH" class="btn btn-sm btn-primary pull-right">Save</button>
          </div>
        </div>
      </form>

      <div class="row">
        <div class="col-md-6">
          <div class="box">
            <div class="box-header with-border"><h3 class="box-title">Plans with auto-sleep</h3></div>
            <div class="box-body table-responsive no-padding">
              <table class="table table-hover dz-wrap">
                <thead><tr><th>User</th><th>After</th></tr></thead>
                <tbody>
                  @forelse($plans as $plan)
                    <tr>
                      <td>@if($plan->user)<a href="{{ route('admin.users.view', $plan->user->id) }}">{{ $plan->user->username }}</a>@endif</td>
                      <td>{{ $plan->sleep_minutes }} min</td>
                    </tr>
                  @empty
                    <tr><td colspan="2" class="text-center text-muted">No plan sets auto-sleep.</td></tr>
                  @endforelse
                </tbody>
              </table>
            </div>
          </div>
        </div>
        <div class="col-md-6">
          <div class="box">
            <div class="box-header with-border"><h3 class="box-title">Servers</h3></div>
            <div class="box-body table-responsive no-padding">
              <table class="table table-hover dz-wrap">
                <thead><tr><th>Server</th><th>Choice</th><th>State</th></tr></thead>
                <tbody>
                  @forelse($rows as $row)
                    <tr>
                      <td>@if($row->server)<a href="{{ route('admin.servers.view', $row->server->id) }}">{{ $row->server->name }}</a>@endif</td>
                      <td>{{ $row->enabled === null ? 'follows plan' : ($row->enabled ? 'on' : 'off') }}@if($row->minutes) ({{ $row->minutes }} min)@endif</td>
                      <td>
                        @if($row->sleeping)
                          <span class="label label-default">asleep</span> <small class="text-muted">{{ $row->slept_at?->diffForHumans() }}</small>
                        @else
                          awake
                        @endif
                      </td>
                    </tr>
                  @empty
                    <tr><td colspan="3" class="text-center text-muted">No server has its own setting.</td></tr>
                  @endforelse
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
@endsection
