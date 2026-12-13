@extends('layouts.admin')

@section('title')
  Wake on join
@endsection

@section('content-header')
  <h1>Wake on join<small>Sleeping servers show "sleeping" in the server list and start when someone joins.</small></h1>
  <ol class="breadcrumb">
    <li><a href="{{ route('admin.index') }}">Admin</a></li>
    <li><a href="{{ route('admin.dacatz.extensions') }}">Extensions</a></li>
    <li><a href="{{ route('admin.dacatz.sleep') }}">Auto-sleep</a></li>
    <li class="active">Wake on join</li>
  </ol>
@endsection

@section('content')
  @include('dacatz::admin.partials.mobile')
  <div class="row">
    <div class="col-xs-12">
      @if(!$sleepEnabled)
        <div class="alert alert-warning">
          Wake on join needs <a href="{{ route('admin.dacatz.sleep') }}">Auto-sleep</a>, which is switched off under <a href="{{ route('admin.dacatz.extensions') }}">Extensions</a>.
        </div>
      @elseif(!$enabled)
        <div class="alert alert-warning">
          Wake on join is switched off under <a href="{{ route('admin.dacatz.extensions') }}">Extensions</a>: daemons get an empty list and hold no ports until you turn it on.
        </div>
      @endif

      @if($install)
        <div class="box box-success">
          <div class="box-header with-border"><h3 class="box-title">Install on {{ $install['node'] }}</h3></div>
          <div class="box-body">
            <p>Run this as root on the node (next to Wings). It contains the node's token, which isn't shown again: reset the token if you lose it.</p>
            <pre style="white-space: pre-wrap; user-select: all;">{{ $install['command'] }}</pre>
            <p class="text-muted small">The panel must be able to reach the node on the daemon's API port (open it in the node's firewall for the panel's IP), just like Wings' port.</p>
          </div>
        </div>
      @endif

      <div class="box box-default">
        <div class="box-header with-border"><h3 class="box-title">How it works, and its limits</h3></div>
        <div class="box-body">
          <p class="text-muted small">
            A small daemon (<code>dacatz-doorbell</code>, about 10 MB of RAM, idle between polls) runs next to Wings on each node. Every 12 seconds it asks the
            panel which servers on that node auto-sleep has stopped, and holds their game ports. A server-list ping gets the message below, version
            "Sleeping" and 0/0 players, and never wakes the server. A player who joins frees the port, the panel starts the server through the usual checks
            (plan limits, box guard), and the player is kicked with "Waking up, rejoin in about a minute" (or the reason it couldn't start).
            Before any start of a server the daemon may hold (Start button, Wisard link, API, console) the panel asks the daemon to free the port first;
            if the daemon is down, the panel logs it and starts anyway.
          </p>
          <ul class="text-muted small">
            <li><strong>Java Edition only.</strong> Bedrock players (and Geyser, which uses UDP) can't wake a server.</li>
            <li>Players are kicked once and have to rejoin. A big modpack can take 1–3 minutes to boot.</li>
            <li>Only servers auto-sleep stopped are covered. A server someone stopped by hand stays off.</li>
            <li>One wake per server per 2 minutes. More than 5 wake attempts in 10 minutes from players who never show up pauses wake on join for that server for an hour and posts to the staff feed.</li>
          </ul>
        </div>
      </div>

      <form action="{{ route('admin.dacatz.doorbell') }}" method="POST">
        <div class="box">
          <div class="box-header with-border"><h3 class="box-title">Settings</h3></div>
          <div class="box-body">
            <div class="row">
              <div class="form-group col-md-6">
                <label class="control-label">Server list message (MOTD)</label>
                <input type="text" name="motd" maxlength="{{ \Pterodactyl\Dacatz\Doorbell\DoorbellSettings::MAX_MOTD }}" class="form-control" value="{{ old('motd', $settings->motd()) }}" placeholder="{{ \Pterodactyl\Dacatz\Doorbell\DoorbellSettings::DEFAULT_MOTD }}">
              </div>
              <div class="form-group col-md-2">
                <label class="control-label">Daemon API port</label>
                <input type="number" min="1" max="65535" name="api_port" class="form-control" value="{{ old('api_port', $settings->apiPort()) }}">
                <p class="text-muted small">Used in new install commands.</p>
              </div>
              <div class="col-md-4">
                <input type="hidden" name="default_on" value="0">
                <div class="checkbox checkbox-primary"><input type="checkbox" id="dz_default_on" name="default_on" value="1" @if($settings->defaultOn()) checked @endif><label for="dz_default_on">On by default</label></div>
                <p class="text-muted small">When neither the server nor its plan says. Plans set their own default on each user's page; owners can change it per server in the Auto-sleep card.</p>
                <input type="hidden" name="notify_owner" value="0">
                <div class="checkbox checkbox-primary"><input type="checkbox" id="dz_notify_owner" name="notify_owner" value="1" @if($settings->notifyOwner()) checked @endif><label for="dz_notify_owner">DM the owner (Wisard) when a join wakes their server</label></div>
              </div>
            </div>
          </div>
          <div class="box-footer">
            {{ csrf_field() }}
            <button type="submit" name="_method" value="PATCH" class="btn btn-sm btn-primary pull-right">Save</button>
          </div>
        </div>
      </form>

      <div class="box">
        <div class="box-header with-border"><h3 class="box-title">Nodes</h3></div>
        <div class="box-body">
          @foreach($binaries as $arch => $built)
            @unless($built)
              <p class="text-warning small">The {{ $arch }} binary isn't built on the panel, so install commands can't download it. Run <code>make build</code> in <code>dacatz-doorbell/</code> (needs Go), or copy a release build to <code>storage/app/dacatz/doorbell/dacatz-doorbell-{{ $arch }}</code>.</p>
            @endunless
          @endforeach
        </div>
        <div class="box-body table-responsive no-padding">
          <table class="table table-hover dz-wrap">
            <thead><tr><th>Node</th><th>Doorbell</th><th>Last seen</th><th>Ports held</th><th>Version</th><th></th></tr></thead>
            <tbody>
              @foreach($nodes as $node)
                @php($daemon = $daemons->get($node->id))
                <tr>
                  <td><a href="{{ route('admin.nodes.view', $node->id) }}">{{ $node->name }}</a></td>
                  <td>
                    @if(!$daemon)
                      <span class="label label-default">not installed</span>
                    @elseif($daemon->online())
                      <span class="label label-success">online</span>
                    @elseif($daemon->last_seen_at)
                      <span class="label label-danger">offline</span>
                    @else
                      <span class="label label-warning">waiting for first poll</span>
                    @endif
                  </td>
                  <td>{{ $daemon?->last_seen_at?->diffForHumans() ?? '—' }}</td>
                  <td>{{ $daemon ? $daemon->ports_held : '—' }}</td>
                  <td>{{ $daemon?->version ?? '—' }}@if($daemon?->api_port) <small class="text-muted">({{ $daemon->api_scheme ?? 'http' }}, port {{ $daemon->api_port }})</small>@endif</td>
                  <td class="text-right">
                    <form action="{{ route('admin.dacatz.doorbell.token', $node->id) }}" method="POST" style="display:inline">
                      {{ csrf_field() }}
                      <button type="submit" class="btn btn-xs btn-primary" @if($daemon) onclick="return confirm('Reset the token? The daemon on this node stops working until you run the new install command.')" @endif>
                        {{ $daemon ? 'Reset token' : 'Set up' }}
                      </button>
                    </form>
                    @if($daemon)
                      <form action="{{ route('admin.dacatz.doorbell.destroy', $node->id) }}" method="POST" style="display:inline">
                        {{ csrf_field() }}
                        {{ method_field('DELETE') }}
                        <button type="submit" class="btn btn-xs btn-danger" onclick="return confirm('Remove the doorbell for this node? Its daemon stops holding ports.')">Remove</button>
                      </form>
                    @endif
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      </div>

      @if($paused->isNotEmpty())
        <div class="box box-warning">
          <div class="box-header with-border"><h3 class="box-title">Paused servers</h3></div>
          <div class="box-body table-responsive no-padding">
            <table class="table table-hover dz-wrap">
              <thead><tr><th>Server</th><th>Paused until</th><th></th></tr></thead>
              <tbody>
                @foreach($paused as $row)
                  <tr>
                    <td>@if($row->server)<a href="{{ route('admin.servers.view', $row->server->id) }}">{{ $row->server->name }}</a>@endif</td>
                    <td>{{ $row->doorbell_paused_until->diffForHumans() }}</td>
                    <td class="text-right">
                      <form action="{{ route('admin.dacatz.doorbell.unpause', $row->id) }}" method="POST">
                        {{ csrf_field() }}
                        <button type="submit" class="btn btn-xs btn-default">Resume now</button>
                      </form>
                    </td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
        </div>
      @endif
    </div>
  </div>
@endsection
