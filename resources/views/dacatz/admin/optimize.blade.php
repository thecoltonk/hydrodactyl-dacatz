@extends('layouts.admin')

@section('title')
  Auto-optimize
@endsection

@section('content-header')
  <h1>Auto-optimize<small>Performance mods, JVM flags and config tuning for new and reinstalled Minecraft servers.</small></h1>
  <ol class="breadcrumb">
    <li><a href="{{ route('admin.index') }}">Admin</a></li>
    <li><a href="{{ route('admin.dacatz.extensions') }}">Extensions</a></li>
    <li class="active">Auto-optimize</li>
  </ol>
@endsection

@section('content')
  @include('dacatz::admin.partials.mobile')
  <div class="row">
    <div class="col-xs-12">
      @unless($enabled)
        <div class="alert alert-warning">
          Auto-optimize is switched off under <a href="{{ route('admin.dacatz.extensions') }}">Extensions</a>: nothing runs until you turn it on.
        </div>
      @endunless

      <form action="{{ route('admin.dacatz.optimize') }}" method="POST">
        <div class="box">
          <div class="box-header with-border"><h3 class="box-title">What runs</h3></div>
          <div class="box-body">
            <p class="text-muted small">
              Runs once a new server finishes installing, and again after every modpack install. Owners can switch it off per server on their
              Settings page. If the first start afterwards crashes, the mods it added (and the JVM flags) are removed again and the owner sees a notice.
            </p>
            <div class="row">
              <div class="col-md-6">
                <input type="hidden" name="default_on" value="0">
                <div class="checkbox checkbox-primary"><input type="checkbox" id="dz_default_on" name="default_on" value="1" @if($settings->defaultOn()) checked @endif><label for="dz_default_on">On for new servers</label></div>
                <input type="hidden" name="jvm_flags" value="0">
                <div class="checkbox checkbox-primary"><input type="checkbox" id="dz_jvm_flags" name="jvm_flags" value="1" @if($settings->jvmFlags()) checked @endif><label for="dz_jvm_flags">Aikar's JVM flags, heap sized a bit under the server's memory limit</label></div>
                <input type="hidden" name="simulation_distance" value="0">
                <div class="checkbox checkbox-primary"><input type="checkbox" id="dz_simulation_distance" name="simulation_distance" value="1" @if($settings->simulationDistance()) checked @endif><label for="dz_simulation_distance">Scale <code>simulation-distance</code> to the CPU limit (view-distance is left alone)</label></div>
                <input type="hidden" name="paper_tuning" value="0">
                <div class="checkbox checkbox-primary"><input type="checkbox" id="dz_paper_tuning" name="paper_tuning" value="1" @if($settings->paperTuning()) checked @endif><label for="dz_paper_tuning">Paper/Spigot: tune entity activation and despawn ranges (no mods there)</label></div>
              </div>
              <div class="form-group col-md-6">
                <label class="control-label">Chunky pregen radius (blocks)</label>
                <input type="number" name="pregen_radius" min="0" max="50000" class="form-control" value="{{ old('pregen_radius', $settings->pregenRadius()) }}">
                <p class="text-muted small">Started once the first boot succeeds. 0 turns it off. Big radii keep a CPU core busy for a long time.</p>
              </div>
            </div>
          </div>
        </div>

        <div class="box">
          <div class="box-header with-border"><h3 class="box-title">Performance mods</h3></div>
          <div class="box-body">
            <p class="text-muted small">
              Modrinth slugs per loader family: <code>fabric</code> is used for Fabric and Quilt, <code>forge</code> for Forge and NeoForge.
              Each mod is skipped if the pack already has it, if Modrinth has no build for the server's loader and Minecraft version, if it's client-only,
              or if Modrinth says it's incompatible with (or needs) something. <code>skip_if</code> lists mods that make this one unnecessary.
            </p>
            <textarea name="mods" rows="22" class="form-control" style="font-family: monospace;">{{ old('mods', $modsJson) }}</textarea>
            @error('mods')<p class="text-danger small">{{ $message }}</p>@enderror
          </div>
          <div class="box-footer">
            {{ csrf_field() }}
            <button type="submit" name="_method" value="PATCH" class="btn btn-sm btn-primary pull-right">Save</button>
          </div>
        </div>
      </form>

      <div class="box">
        <div class="box-header with-border"><h3 class="box-title">Recent servers</h3></div>
        <div class="box-body table-responsive no-padding">
          <table class="table table-hover dz-wrap">
            <thead><tr><th>Server</th><th>Status</th><th>Target</th><th>Added</th><th>Notice</th></tr></thead>
            <tbody>
              @forelse($rows as $row)
                <tr>
                  <td>
                    @if($row->server)<a href="{{ route('admin.servers.view', $row->server->id) }}">{{ $row->server->name }}</a>@endif
                    @unless($row->enabled)<span class="label label-default">off</span>@endunless
                  </td>
                  <td><span class="label label-{{ ['done' => 'success', 'rolled_back' => 'warning', 'failed' => 'danger', 'running' => 'info', 'awaiting_boot' => 'info'][$row->status] ?? 'default' }}">{{ str_replace('_', ' ', $row->status) }}</span></td>
                  <td>{{ ucfirst((string) $row->loader) }} {{ $row->minecraft }}</td>
                  <td>{{ collect($row->added ?? [])->pluck('title')->implode(', ') ?: '–' }}</td>
                  <td><small>{{ $row->notice }}</small></td>
                </tr>
              @empty
                <tr><td colspan="5" class="text-center text-muted">No server has been optimized yet.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
@endsection
