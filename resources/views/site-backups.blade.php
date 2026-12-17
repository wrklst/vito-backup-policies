@php
    use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRestore;
    use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRun;
    use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Modes;

    $base = url('/site-backups');
    // Inside Vito's layout the page runs in a frame and shows one server; every form has to come back to that.
    $suffix = $query === [] ? '' : '?'.http_build_query($query);
    $kinds = ['daily' => 'days', 'weekly' => 'weeks', 'monthly' => 'months', 'yearly' => 'years'];
    $keeps = fn (array $numbers): string => \App\Vito\Plugins\Wrklst\VitoBackupPolicies\Retention::describe(...$numbers);
    $size = function (?int $bytes): string {
        if ($bytes === null) { return '–'; }
        foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $unit) { if ($bytes < 1024 || $unit === 'TB') { return ($unit === 'B' ? $bytes : number_format($bytes, $bytes < 10 ? 1 : 0)).' '.$unit; } $bytes /= 1024; }
    };
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @if ($busy)
        <meta http-equiv="refresh" content="8">
    @endif
    @if ($embed)
        <style>body { background: transparent !important; } main { padding-top: 20px !important; }</style>
        <script>
            // Inside Vito's page, that page decides the appearance, also when it is switched while this is open.
            try {
                const theirs = window.parent.document.documentElement;
                const follow = () => document.documentElement.classList.toggle('dark', theirs.classList.contains('dark'));
                new MutationObserver(follow).observe(theirs, { attributes: true, attributeFilter: ['class'] });
                document.addEventListener('DOMContentLoaded', follow);
            } catch (e) {}
        </script>
    @endif
    <title>Site Backups · {{ config('app.name', 'VitoDeploy') }}</title>
    <script>
        (() => {
            let mode = 'system';
            try { mode = localStorage.getItem('appearance') || mode; } catch (e) {}
            document.documentElement.classList.toggle('dark', mode === 'dark' || (mode !== 'light' && window.matchMedia('(prefers-color-scheme: dark)').matches));
        })();
    </script>
    <style>
        :root { --bg: #fafafa; --card: #fff; --text: #18181b; --muted: #71717a; --border: #e4e4e7; --accent: #18181b; --accent-text: #fff;
            --warn-bg: #fef3c7; --warn-text: #92400e; --ok-bg: #dcfce7; --ok-text: #166534; --bad-bg: #fee2e2; --bad-text: #991b1b; --info-bg: #e0f2fe; --info-text: #075985; --row: #f4f4f5; }
        .dark { --bg: #09090b; --card: #18181b; --text: #fafafa; --muted: #a1a1aa; --border: #27272a; --accent: #fafafa; --accent-text: #18181b;
            --warn-bg: #451a03; --warn-text: #fcd34d; --ok-bg: #052e16; --ok-text: #86efac; --bad-bg: #450a0a; --bad-text: #fca5a5; --info-bg: #082f49; --info-text: #7dd3fc; --row: #1f1f23; }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg); color: var(--text); font: 14px/1.5 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; -webkit-font-smoothing: antialiased; }
        main { max-width: 1100px; margin: 0 auto; padding: 32px 20px 64px; }
        h1 { font-size: 24px; font-weight: 600; margin: 0; }
        h2 { font-size: 15px; font-weight: 600; margin: 32px 0 8px; display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: center; justify-content: space-between; }
        p { margin: 0; }
        a { color: inherit; }
        .muted { color: var(--muted); }
        .btn { display: inline-flex; align-items: center; height: 30px; padding: 0 12px; border-radius: 6px; border: 1px solid var(--border); background: var(--card); color: var(--text); font: inherit; font-weight: 500; cursor: pointer; }
        .btn { text-decoration: none; }
        .btn:hover { background: var(--row); }
        .btn-primary { background: var(--accent); color: var(--accent-text); border-color: var(--accent); }
        /* A filled button keeps its colours when hovered; the plain hover would put dark text on a dark ground. */
        .btn-primary:hover { background: var(--accent); color: var(--accent-text); opacity: .85; }
        .btn[disabled] { opacity: .5; cursor: default; }
        .btn[disabled]:hover { background: var(--card); }
        .btn-primary[disabled]:hover { background: var(--accent); opacity: .5; }
        .btn-danger { color: var(--bad-text); }
        .btn:focus-visible, summary:focus-visible, input:focus-visible, select:focus-visible { outline: 2px solid var(--text); outline-offset: 2px; }
        select, input[type=text], input[type=number] { height: 30px; padding: 0 8px; border-radius: 6px; border: 1px solid var(--border); background: var(--card); color: var(--text); font: inherit; }
        .notice { margin-top: 16px; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--info-bg); color: var(--info-text); }
        .card { background: var(--card); border: 1px solid var(--border); border-radius: 8px; overflow: hidden; }
        .site { border-top: 1px solid var(--border); }
        .site:first-child { border-top: 0; }
        summary { list-style: none; cursor: pointer; display: grid; grid-template-columns: minmax(180px, 2fr) 130px minmax(150px, 1.4fr) 90px 90px; gap: 12px; align-items: center; padding: 10px 14px; }
        summary::-webkit-details-marker { display: none; }
        summary:hover { background: var(--row); }
        .domain { font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .num { font-variant-numeric: tabular-nums; }
        .badge { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; font-weight: 500; white-space: nowrap; }
        .warn { background: var(--warn-bg); color: var(--warn-text); } .ok { background: var(--ok-bg); color: var(--ok-text); }
        .bad { background: var(--bad-bg); color: var(--bad-text); } .info { background: var(--info-bg); color: var(--info-text); } .off { background: var(--row); color: var(--muted); }
        .detail { padding: 4px 14px 16px; }
        .tools { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 8px 0 12px; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; font-size: 12px; font-weight: 500; color: var(--muted); padding: 4px 8px 4px 0; border-bottom: 1px solid var(--border); }
        td { padding: 6px 8px 6px 0; border-bottom: 1px dashed var(--border); vertical-align: top; }
        pre { margin: 6px 0 0; padding: 10px 12px; border-radius: 6px; background: var(--row); font: 12px/1.5 ui-monospace, SFMono-Regular, Menlo, monospace; white-space: pre-wrap; overflow-wrap: anywhere; max-height: 260px; overflow: auto; }
        .restore { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
        .keep { margin-top: 20px; padding: 14px; }
        .keep h3 { margin: 0 0 8px; font-size: 14px; font-weight: 600; }
        .numbers { display: flex; flex-wrap: wrap; gap: 8px 14px; align-items: center; }
        .numbers label { display: inline-flex; gap: 6px; align-items: center; }
        .numbers input[type=number] { width: 64px; }
        .own > summary { display: inline; padding: 0; color: var(--muted); text-decoration: underline; }
        .own > summary:hover { background: none; color: var(--text); }
        .own[open] { flex-basis: 100%; }
        .own .numbers { padding-top: 8px; }
        .what { display: grid; gap: 10px; max-width: 640px; padding-top: 8px; }
        .what label { display: grid; gap: 4px; }
        .what select, .what textarea { font: inherit; padding: 6px 8px; border: 1px solid var(--border); border-radius: 6px; background: var(--card, transparent); color: inherit; }
        .what textarea { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; }
        .what .btn { justify-self: start; }
        .restore input[type=text] { width: 190px; }
        @media (max-width: 760px) { summary { grid-template-columns: 1fr auto; } summary > .cell { display: none; } }
    </style>
</head>
<body>
<main>
    <h1>{{ $embed ? 'Backups' : 'Site Backups' }}</h1>
    <p class="muted" style="margin-top:4px">One archive per site and night with its files and its databases, taken from a copy so nothing changes while it is packed. The nightly round starts at {{ $startsAt }}; the sites of a server are backed up one after the other.</p>

    @if (session('site-backups.status'))
        <p class="notice" role="status">{{ session('site-backups.status') }}</p>
    @endif

    @if ($embed)
        <p class="muted" style="margin-top:8px">These are the backups of whole sites. <a href="#" onclick="window.parent.postMessage('site-backups:native', location.origin); return false;">Vito's own backups of single databases and directories</a> are still there.</p>
    @endif

    <section class="card keep">
        <h3>How long backups are kept</h3>
        @if ($isAdmin)
            <form method="post" action="{{ $base }}/retention{{ $suffix }}" class="numbers">
                @csrf
                @foreach ($kinds as $kind => $unit)
                    <label><input type="number" name="{{ $kind }}" min="{{ $kind === 'daily' ? 1 : 0 }}" max="{{ $kind === 'yearly' ? 100 : 366 }}" required value="{{ $standard[$kind] }}"> {{ $unit }}</label>
                @endforeach
                <button class="btn">Save</button>
            </form>
        @else
            <p>{{ ucfirst($keeps($standard)) }}</p>
        @endif
        <p class="muted" style="margin-top:8px">One backup of each of the last days, weeks, months and years; 0 keeps none of that kind. Holds for every site without numbers of its own.</p>
    </section>

    @forelse ($servers as $server)
        @php
            $unplanned = $server->sites->filter(fn ($site) => ! $plans->has($site->id) && $canChange($site));
            $available = $storages($server);
        @endphp
        <h2>
            <span>{{ $server->name }} <span class="muted" style="font-weight:400">· {{ $server->project?->name }}</span></span>
            @if ($unplanned->isNotEmpty() && $available->isNotEmpty())
                <form method="post" action="{{ $base }}/servers/{{ $server->id }}/enable{{ $suffix }}" class="restore">
                    @csrf
                    <label class="muted" for="storage-{{ $server->id }}" style="font-weight:400">{{ $unplanned->count() }} {{ Str::plural('site', $unplanned->count()) }} without backup</label>
                    <select name="storage" id="storage-{{ $server->id }}">
                        @foreach ($available as $storage)
                            <option value="{{ $storage->id }}">{{ $storage->profile }} ({{ $storage->provider }})</option>
                        @endforeach
                    </select>
                    <button class="btn btn-primary">Back them up</button>
                </form>
            @elseif ($unplanned->isNotEmpty())
                <span class="muted" style="font-weight:400">Add an S3 or local storage provider in Vito to back these sites up.</span>
            @endif
        </h2>
        <div class="card">
            @forelse ($server->sites->sortBy('domain') as $site)
                @php
                    $plan = $plans->get($site->id);
                    $list = $runs->get($site->id, collect());
                    $last = $list->first();
                    $good = $list->firstWhere('status', SiteRun::CREATED);
                    $restore = $restores->get($site->id, collect())->first();
                    [$class, $label] = match (true) {
                        $restore?->isOpen() => ['info', 'Restoring'],
                        $last?->status === SiteRun::RUNNING => ['info', 'Backing up'],
                        $last?->status === SiteRun::PENDING => ['info', 'In line'],
                        $plan === null => ['off', 'No backup'],
                        ! $plan->enabled => ['off', 'Paused'],
                        $last?->status === SiteRun::FAILED => ['bad', 'Failed'],
                        $good !== null && $good->created_at->gt(now()->subHours(36)) => ['ok', 'Backed up'],
                        $good !== null => ['warn', 'Out of date'],
                        default => ['warn', 'No backup yet'],
                    };
                @endphp
                <details class="site" @if ($last?->status === SiteRun::FAILED || $restore?->isOpen()) open @endif>
                    <summary>
                        <span class="domain">{{ $site->domain }}</span>
                        <span><span class="badge {{ $class }}">{{ $label }}</span></span>
                        <span class="cell muted">{{ $good ? $good->created_at->diffForHumans() : 'never' }}</span>
                        <span class="cell num">{{ $size($good?->size) }}</span>
                        <span class="cell num muted">{{ $list->where('status', SiteRun::CREATED)->count() }} kept</span>
                    </summary>
                    <div class="detail">
                        @if ($canChange($site))
                            <div class="tools">
                                @if ($plan)
                                    <form method="post" action="{{ $base }}/sites/{{ $site->id }}/run{{ $suffix }}">@csrf<button class="btn btn-primary" @disabled($last?->isOpen())>Back up now</button></form>
                                    <form method="post" action="{{ $base }}/sites/{{ $site->id }}/plan{{ $suffix }}">@csrf<input type="hidden" name="enabled" value="{{ $plan->enabled ? 0 : 1 }}"><button class="btn">{{ $plan->enabled ? 'Pause nightly backups' : 'Resume nightly backups' }}</button></form>
                                    <span class="muted">Keeps {{ $plan->describe() }}{{ $plan->own_retention ? ' (own numbers)' : '' }}</span>
                                    <details class="own">
                                        <summary>Change</summary>
                                        <div class="numbers">
                                            <form method="post" action="{{ $base }}/sites/{{ $site->id }}/plan{{ $suffix }}" class="numbers">
                                                @csrf
                                                @foreach ($kinds as $kind => $unit)
                                                    <label><input type="number" name="{{ $kind }}" min="{{ $kind === 'daily' ? 1 : 0 }}" max="{{ $kind === 'yearly' ? 100 : 366 }}" required value="{{ $plan->retention()[$kind] ?? 100 }}"> {{ $unit }}</label>
                                                @endforeach
                                                <button class="btn">Save for this site</button>
                                            </form>
                                            @if ($plan->own_retention)
                                                <form method="post" action="{{ $base }}/sites/{{ $site->id }}/plan{{ $suffix }}">@csrf<input type="hidden" name="own_retention" value="0"><button class="btn">Back to the standard</button></form>
                                            @endif
                                        </div>
                                    </details>
                                    @php
                                        $mode = $plan->modeOrAuto();
                                        $found = $good?->mode;
                                        $deployed = Modes::deployed($site);
                                    @endphp
                                    <details class="own">
                                        <summary>What is backed up: {{ Modes::LABELS[$mode] }}{{ $mode === Modes::AUTO && $found ? ', found out: '.Modes::LABELS[$found] : '' }}{{ $plan->paths ? ' + '.count($plan->paths).' listed' : '' }}</summary>
                                        <form method="post" action="{{ $base }}/sites/{{ $site->id }}/plan{{ $suffix }}" class="what">
                                            @csrf
                                            <p class="muted">{{ ucfirst(Modes::describe($mode === Modes::AUTO && $found ? $found : $mode, $deployed)) }}.</p>
                                            <label>Kind of site
                                                <select name="mode">
                                                    @foreach (Modes::LABELS as $value => $label)
                                                        <option value="{{ $value }}" @selected($value === $mode)>{{ $label }}</option>
                                                    @endforeach
                                                </select>
                                            </label>
                                            <label>Also these files and folders, one a line
                                                <textarea name="paths" rows="3" placeholder="storage/app/private{{ $isAdmin ? "\n/etc/nginx/conf.d/extra.conf" : '' }}">{{ implode("\n", $plan->paths ?? []) }}</textarea>
                                            </label>
                                            <label>Databases, one a line; empty finds them by itself
                                                <textarea name="databases" rows="2">{{ implode("\n", $plan->databases ?? []) }}</textarea>
                                            </label>
                                            <p class="muted">Paths are relative to the site{{ $isAdmin ? '; as an administrator you may also list absolute paths anywhere on the server' : '' }}. With "Only what is listed" nothing else is taken.</p>
                                            <button class="btn">Save</button>
                                        </form>
                                    </details>
                                @elseif ($available->isNotEmpty())
                                    <form method="post" action="{{ $base }}/sites/{{ $site->id }}/plan{{ $suffix }}" class="restore">
                                        @csrf
                                        <select name="storage" aria-label="Storage for {{ $site->domain }}">
                                            @foreach ($available as $storage)
                                                <option value="{{ $storage->id }}">{{ $storage->profile }} ({{ $storage->provider }})</option>
                                            @endforeach
                                        </select>
                                        <button class="btn btn-primary">Back this site up</button>
                                    </form>
                                @endif
                            </div>
                        @endif

                        @if ($restore && ($restore->isOpen() || $restore->status === SiteRestore::FAILED || $restore->finished_at?->gt(now()->subDay())))
                            <p><span class="badge {{ $restore->status === SiteRestore::FAILED ? 'bad' : ($restore->status === SiteRestore::RESTORED ? 'ok' : 'info') }}">Restore: {{ $restore->status }}</span>
                                <span class="muted">{{ $restore->what }} from backup #{{ $restore->run_id }}{{ $restore->finished_at ? ', '.$restore->finished_at->diffForHumans() : '' }}</span></p>
                            @if ($restore->message)<p style="margin-top:4px">{{ $restore->message }}</p>@endif
                            @if ($restore->log && $restore->status !== SiteRestore::RESTORED)<pre>{{ $restore->log }}</pre>@endif
                        @endif

                        @if ($last && $last->status !== SiteRun::CREATED && ($last->message || $last->log))
                            <p style="margin-top:8px"><strong>{{ $last->status === SiteRun::FAILED ? 'The last backup failed' : 'The backup that is running' }}</strong>{{ $last->message ? ': '.$last->message : '' }}</p>
                            @if ($last->log)<pre>{{ $last->log }}</pre>@endif
                        @endif

                        @if ($list->where('status', SiteRun::CREATED)->isNotEmpty())
                            <table style="margin-top:12px">
                                <thead><tr><th>Backup</th><th>Size</th><th>Holds</th><th>Download</th><th>Restore</th></tr></thead>
                                <tbody>
                                @foreach ($list->where('status', SiteRun::CREATED)->take(40) as $run)
                                    <tr>
                                        <td>{{ $run->created_at->toDayDateTimeString() }}<br><span class="muted">#{{ $run->id }} · {{ $run->trigger === SiteRun::BEFORE_RESTORE ? 'before a restore' : $run->trigger }}</span></td>
                                        <td class="num">{{ $size($run->size) }}</td>
                                        <td>{{ number_format((int) $run->files) }} files<br><span class="muted">{{ collect($run->databases)->map(fn ($db) => "{$db['name']} ({$db['tables']} tables)")->implode(', ') ?: 'no database' }}</span></td>
                                        <td>
                                            @if ($canChange($site))
                                                <a class="btn" href="{{ $base }}/runs/{{ $run->id }}/download{{ $suffix }}" target="_blank" rel="noopener" title="Download the archive ({{ $size($run->size) }}) from the storage">Download</a>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($canChange($site))
                                                <form method="post" action="{{ $base }}/runs/{{ $run->id }}/restore{{ $suffix }}" class="restore">
                                                    @csrf
                                                    <select name="what" aria-label="What to restore"><option value="all">Files and database</option><option value="files">Files only</option><option value="database">Database only</option></select>
                                                    <input type="text" name="confirm" placeholder="type {{ $site->domain }}" aria-label="Type the domain to confirm" autocomplete="off">
                                                    <button class="btn btn-danger" @disabled($restore?->isOpen())>Restore</button>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                            <p class="muted" style="margin-top:8px">A download is one .tar.gz with the files in <code>files/</code> and the databases in <code>database/</code>; files listed outside the site are in <code>extra/</code>, volumes and databases of containers in <code>docker/</code>. A restore replaces what the site has now with what the backup holds; the present state is backed up first.</p>
                        @endif
                    </div>
                </details>
            @empty
                <p class="muted" style="padding:16px 14px">This server has no sites.</p>
            @endforelse
        </div>
    @empty
        <p class="muted" style="margin-top:24px">No servers yet.</p>
    @endforelse
</main>
</body>
</html>
