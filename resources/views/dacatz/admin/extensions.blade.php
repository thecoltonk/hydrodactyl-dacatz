@extends('layouts.admin')

@section('title')
  Extensions
@endsection

@section('content-header')
  <h1>Extensions<small>Turn each Da Catz addition on or off, for everyone or for some plans.</small></h1>
  <ol class="breadcrumb">
    <li><a href="{{ route('admin.index') }}">Admin</a></li>
    <li class="active">Extensions</li>
  </ol>
@endsection

@section('content')
  @include('dacatz::admin.partials.mobile')
  <div class="row">
    <div class="col-xs-12">
      <div class="alert alert-info">
        A switched-off extension disappears for everyone: its tabs are hidden and its API answers 404.
        <strong>Some plans</strong> limits it to the users whose plan you tick (for server features, the server owner's plan
        counts, so subusers see what the owner gets). Admins always get extensions that are on.
        @if(count($plans) === 0)
          No user has a plan yet; give one under Users → user → Server Plan to limit extensions by plan.
        @endif
      </div>
      <form action="{{ route('admin.dacatz.extensions') }}" method="POST">
        <div class="box">
          <div class="box-body table-responsive no-padding">
            <table class="table table-hover dz-wrap">
              <thead>
                <tr>
                  <th style="width: 90px;">On</th>
                  <th>Extension</th>
                  <th style="width: 360px;">Who gets it</th>
                </tr>
              </thead>
              <tbody>
                @foreach($catalogue as $key => $info)
                  @php($row = $state[$key])
                  <tr>
                    <td>
                      <input type="hidden" name="extensions[{{ $key }}][enabled]" value="0" />
                      <input type="checkbox" name="extensions[{{ $key }}][enabled]" value="1" id="ext-{{ $key }}" @if($row['enabled']) checked @endif />
                    </td>
                    <td>
                      <label for="ext-{{ $key }}" style="margin-bottom: 2px;">{{ $info['name'] }}</label>
                      @if(isset($settingsLinks[$key]))
                        <a href="{{ $settingsLinks[$key] }}" class="small" style="margin-left: 6px;"><i class="bi bi-gear"></i> Settings</a>
                      @endif
                      <p class="text-muted small" style="margin: 0;">{{ $info['description'] }}</p>
                    </td>
                    <td>
                      @if($info['per_plan'])
                        <select name="extensions[{{ $key }}][scope]" class="form-control input-sm" data-scope="{{ $key }}">
                          <option value="everyone" @if($row['scope'] === 'everyone') selected @endif>Everyone</option>
                          <option value="plans" @if($row['scope'] === 'plans') selected @endif>Some plans</option>
                        </select>
                        <div data-plans="{{ $key }}" style="margin-top: 6px; @if($row['scope'] !== 'plans') display: none; @endif">
                          @forelse($plans as $plan)
                            <label class="small" style="font-weight: normal; margin-right: 10px;">
                              <input type="checkbox" name="extensions[{{ $key }}][plans][]" value="{{ $plan['id'] }}" @if(in_array($plan['id'], $row['plans'], true)) checked @endif />
                              {{ $plan['label'] }}
                            </label>
                          @empty
                            <span class="text-muted small">No plans yet.</span>
                          @endforelse
                        </div>
                      @else
                        <span class="text-muted small">Whole panel</span>
                      @endif
                    </td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
          <div class="box-footer">
            {{ csrf_field() }}
            <button type="submit" name="_method" value="PATCH" class="btn btn-sm btn-primary pull-right">Save</button>
          </div>
        </div>
      </form>
    </div>
  </div>
@endsection

@section('footer-scripts')
  @parent
  <script>
    document.querySelectorAll('[data-scope]').forEach(function (select) {
      select.addEventListener('change', function () {
        document.querySelector('[data-plans="' + select.dataset.scope + '"]').style.display = select.value === 'plans' ? '' : 'none';
      });
    });
  </script>
@endsection
