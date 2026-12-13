@extends('layouts.admin')

@section('title')
  Cord
@endsection

@section('content-header')
  <h1>Cord<small>Bridge Minecraft chat to Discord with Simple Discord Link.</small></h1>
  <ol class="breadcrumb">
    <li><a href="{{ route('admin.index') }}">Admin</a></li>
    <li><a href="{{ route('admin.dacatz.extensions') }}">Extensions</a></li>
    <li class="active">Cord</li>
  </ol>
@endsection

@section('content')
  @include('dacatz::admin.partials.mobile')
  <div class="row">
    <div class="col-xs-12">
      @unless($enabled)
        <div class="alert alert-warning">
          Cord is switched off under <a href="{{ route('admin.dacatz.extensions') }}">Extensions</a>. Servers can't turn it on until you enable it there.
          Servers that already have it keep the mod until their owner turns Cord off.
        </div>
      @endunless

      <form action="{{ route('admin.dacatz.cord') }}" method="POST">
        <div class="box">
          <div class="box-header with-border"><h3 class="box-title">Bot</h3></div>
          <div class="box-body">
            <p class="text-muted small">
              Create a Discord application with a bot (Message Content intent on), invite it to your Discord server, and paste its token here.
              The token is stored encrypted in the panel and written into each server's SDLink config, which encrypts it again on first load.
            </p>
            <div class="row">
              <div class="form-group col-md-6">
                <label class="control-label">Bot token</label>
                <input type="password" name="bot_token" class="form-control" autocomplete="new-password"
                       placeholder="{{ $settings->hasToken() ? 'Saved. Leave empty to keep it.' : 'Paste the bot token' }}">
                @if($settings->hasToken())
                  <div class="checkbox checkbox-primary"><input type="checkbox" id="dz_clear_token" name="clear_token" value="1"><label for="dz_clear_token">Remove the saved token</label></div>
                @endif
              </div>
              <div class="form-group col-md-6">
                <label class="control-label">Primary server</label>
                <select name="primary_server_id" class="form-control">
                  <option value="0">None</option>
                  @foreach($candidates as $server)
                    <option value="{{ $server->id }}" @if($settings->primaryServerId() === $server->id) selected @endif>{{ $server->name }} ({{ $server->uuidShort }})</option>
                  @endforeach
                </select>
                <p class="text-muted small">
                  One server per bot token posts the bot's status and channel-topic updates (every 30 seconds). Every other Cord server has them off,
                  so they don't fight over the same bot. Only servers with Cord on are listed.
                </p>
              </div>
            </div>
          </div>
        </div>

        <div class="box">
          <div class="box-header with-border"><h3 class="box-title">Defaults</h3></div>
          <div class="box-body">
            <p class="text-muted small">Owners can override the channel and name per server on their server's Settings page.</p>
            <div class="row">
              <div class="form-group col-md-4">
                <label class="control-label">Chat channel ID</label>
                <input type="text" name="channel_id" class="form-control" inputmode="numeric" value="{{ old('channel_id', $settings->channelId()) }}" placeholder="e.g. 123456789012345678">
                <p class="text-muted small">Right-click the channel in Discord (developer mode on) → Copy Channel ID.</p>
              </div>
              <div class="form-group col-md-4">
                <label class="control-label">Server name</label>
                <input type="text" name="server_name" class="form-control" maxlength="64" value="{{ old('server_name', $settings->serverName()) }}">
                <p class="text-muted small">SDLink's <code>serverName</code> (used for webhook messages).</p>
              </div>
              <div class="form-group col-md-4">
                <label class="control-label">Start/stop messages</label>
                <div class="checkbox checkbox-primary">
                  <input type="checkbox" id="dz_name_in_start_stop" name="name_in_start_stop" value="1" @if($settings->nameInStartStop()) checked @endif>
                  <label for="dz_name_in_start_stop">Include the server's name</label>
                </div>
                <p class="text-muted small">"<strong>Survival</strong> is online" instead of "Server is online". Uses the Cord name override if the server has one, else its panel name.</p>
              </div>
            </div>
          </div>
        </div>

        <div class="box box-default collapsed-box">
          <div class="box-header with-border">
            <h3 class="box-title">Advanced</h3>
            <div class="box-tools pull-right"><button type="button" class="btn btn-box-tool" data-widget="collapse"><i class="fa fa-plus"></i></button></div>
          </div>
          <div class="box-body">
            <div class="row">
              <div class="form-group col-md-6">
                <label class="control-label">Modrinth project</label>
                <input type="text" name="project" class="form-control" value="{{ old('project', $settings->project()) }}">
                <p class="text-muted small">Slug or ID of Simple Discord Link on Modrinth. The Universal build is preferred when there is one.</p>
              </div>
              <div class="form-group col-md-6">
                <label class="control-label">Config path</label>
                <input type="text" name="config_path" class="form-control" value="{{ old('config_path', $settings->configPath()) }}">
                <p class="text-muted small">Where SDLink reads its config, relative to the server folder. Changing it doesn't move existing files.</p>
              </div>
            </div>
            <p class="text-muted small">SDLink's experimental Relay System is left off (the template doesn't enable it).</p>
          </div>
        </div>

        <div class="box">
          <div class="box-footer">
            {{ csrf_field() }}
            <small class="text-muted">Saving rewrites the config on every server with Cord on. It applies on each server's next restart.</small>
            <button type="submit" name="_method" value="PATCH" class="btn btn-sm btn-primary pull-right">Save</button>
          </div>
        </div>
      </form>

      <div class="box">
        <div class="box-header with-border"><h3 class="box-title">Servers</h3></div>
        <div class="box-body table-responsive no-padding">
          <table class="table table-hover dz-wrap">
            <thead>
              <tr><th>Server</th><th>Owner</th><th>Status</th><th>Build</th><th>Channel</th></tr>
            </thead>
            <tbody>
              @forelse($rows as $row)
                <tr>
                  <td>
                    @if($row->server)
                      <a href="{{ route('admin.servers.view', $row->server->id) }}">{{ $row->server->name }}</a>
                      @if($settings->primaryServerId() === $row->server_id) <span class="label label-primary">primary</span> @endif
                    @endif
                  </td>
                  <td>{{ $row->server?->user?->username }}</td>
                  <td>
                    <span class="label label-{{ ['active' => 'success', 'failed' => 'danger', 'installing' => 'info', 'removing' => 'info'][$row->status] ?? 'default' }}">{{ $row->status }}</span>
                    @if($row->error)<br><small class="text-danger">{{ $row->error }}</small>@endif
                  </td>
                  <td>
                    @if($row->jar)
                      <code>{{ $row->jar }}</code><br><small class="text-muted">{{ ucfirst((string) $row->loader) }} {{ $row->minecraft }}</small>
                    @else
                      –
                    @endif
                  </td>
                  <td>{{ $row->channel_id ?: 'default' }}</td>
                </tr>
              @empty
                <tr><td colspan="5" class="text-center text-muted">No server has turned Cord on yet.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
@endsection
