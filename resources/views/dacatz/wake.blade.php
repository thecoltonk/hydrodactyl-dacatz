<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>Wake {{ $server->name }}</title>
  <style>
    body { font-family: system-ui, sans-serif; background: #1c1917; color: #f5f0e8; display: flex; min-height: 100vh; align-items: center; justify-content: center; margin: 0; }
    main { max-width: 26rem; padding: 2rem; text-align: center; }
    button { background: #f5f0e8; color: #1c1917; border: 0; border-radius: 999px; padding: .75rem 1.75rem; font-size: 1rem; cursor: pointer; }
    .ok { color: #86efac; } .err { color: #fca5a5; } a { color: #f5f0e8; }
  </style>
</head>
<body>
  <main>
    <h1>{{ $server->name }}</h1>
    @if($result)
      <p class="ok">{{ $result }}</p>
    @elseif($error)
      <p class="err">{{ $error }}</p>
    @else
      <p>This server is asleep because nobody was online.</p>
    @endif
    @unless($result)
      <form method="POST" action="{{ $action }}">
        @csrf
        <button type="submit">Wake it</button>
      </form>
    @endunless
    <p><small><a href="{{ url('/server/' . $server->uuidShort) }}">Open in the panel</a></small></p>
  </main>
</body>
</html>
