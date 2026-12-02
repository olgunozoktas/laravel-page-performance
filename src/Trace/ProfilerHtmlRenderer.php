<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Trace;

/**
 * Renders the local-only floating performance debug card and the self-contained
 * interactive Blade + SQL + Memory Flame-Chart Profiler page (`/_perf/profiler`).
 *
 * Zero external CDN dependencies and CSP-nonce aware.
 */
final readonly class ProfilerHtmlRenderer
{
    /**
     * Render the compact floating debug card injected before `</body>`.
     *
     * @param  array<string, mixed>  $trace
     */
    public static function renderWidget(array $trace, string $traceId, ?string $nonce = null): string
    {
        $nonceAttr = $nonce !== null && $nonce !== '' ? ' nonce="'.htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8').'"' : '';
        $mode = is_string($trace['mode'] ?? null) ? $trace['mode'] : 'optimized';
        $accent = $mode === 'optimized' ? '#10b981' : '#94a3b8';
        $label = $mode === 'optimized' ? 'Perf Engine On' : 'Standard Blade';

        $renderMs = self::formatMs(is_numeric($trace['render_ms'] ?? null) ? (float) $trace['render_ms'] : 0.0);
        $requestMs = self::formatMs(is_numeric($trace['request_ms'] ?? null) ? (float) $trace['request_ms'] : 0.0);
        $sqlCount = is_numeric($trace['sql_count'] ?? null) ? (int) $trace['sql_count'] : 0;
        $sqlDupes = is_numeric($trace['sql_duplicates'] ?? null) ? (int) $trace['sql_duplicates'] : 0;
        $sqlMs = self::formatMs(is_numeric($trace['sql_ms'] ?? null) ? (float) $trace['sql_ms'] : 0.0);
        $peakMb = number_format(is_numeric($trace['peak_memory_mb'] ?? null) ? (float) $trace['peak_memory_mb'] : 0.0, 1);
        $wireKb = number_format((is_numeric($trace['response_bytes'] ?? null) ? (float) $trace['response_bytes'] : 0.0) / 1024, 1);

        /** @var list<array<string, mixed>> $components */
        $components = is_array($trace['components'] ?? null) ? $trace['components'] : [];
        $rows = '';

        foreach (array_slice($components, 0, 5) as $comp) {
            $name = htmlspecialchars(is_string($comp['name'] ?? null) ? $comp['name'] : 'component', ENT_QUOTES, 'UTF-8');
            $count = is_numeric($comp['count'] ?? null) ? (int) $comp['count'] : 1;
            $self = self::formatMs(is_numeric($comp['self_time'] ?? null) ? (float) $comp['self_time'] : 0.0);
            $countTag = $count > 1 ? '<span class="pp-c">&times;'.$count.'</span>' : '';
            $rows .= '<div class="pp-row"><span class="pp-name">'.$name.$countTag.'</span><span class="pp-val">'.$self.'</span></div>';
        }

        $sqlBadge = $sqlDupes > 0
            ? sprintf('%d SQL (%d dup · %s)', $sqlCount, $sqlDupes, $sqlMs)
            : sprintf('%d SQL (%s)', $sqlCount, $sqlMs);

        $profilerHref = '/_perf/profiler?id='.rawurlencode($traceId);

        return <<<HTML
<!-- Laravel Page Performance Debug Card -->
<style{$nonceAttr}>
#pp-dbg{position:fixed;right:18px;bottom:18px;z-index:99999;font-family:ui-sans-serif,system-ui,-apple-system,sans-serif;color:#f8fafc}
#pp-card{background:#0f172a;border:1px solid #1e293b;border-radius:12px;padding:14px 16px;min-width:290px;max-width:340px;box-shadow:0 12px 32px rgba(0,0,0,.45);font-size:12px}
#pp-card .pp-head{display:flex;align-items:center;justify-content:space-between;margin-bottom:6px}
#pp-card .pp-badge{font-size:10px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:{$accent}}
#pp-card .pp-close{background:none;border:0;color:#64748b;cursor:pointer;font-size:15px;line-height:1;padding:2px 4px}
#pp-card .pp-close:hover{color:#fff}
#pp-card .pp-main{font-size:24px;font-weight:700;letter-spacing:-.03em;font-variant-numeric:tabular-nums}
#pp-card .pp-sub{color:#94a3b8;font-size:11px;margin-top:4px;display:flex;flex-wrap:wrap;gap:8px}
#pp-card .pp-list{margin-top:10px;padding-top:8px;border-top:1px solid #1e293b;display:flex;flex-direction:column;gap:4px}
#pp-card .pp-row{display:flex;justify-content:space-between;gap:8px;font-size:11px}
#pp-card .pp-name{color:#cbd5e1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
#pp-card .pp-c{color:#64748b;margin-left:4px;font-size:10px}
#pp-card .pp-val{color:#94a3b8;font-variant-numeric:tabular-nums;flex-shrink:0}
#pp-card .pp-link{display:block;text-align:center;margin-top:10px;padding:7px 10px;border-radius:6px;background:rgba(16,185,129,.12);border:1px solid rgba(16,185,129,.28);color:#34d399;font-weight:600;text-decoration:none;font-size:11px}
#pp-card .pp-link:hover{background:rgba(16,185,129,.2)}
</style>
<div id="pp-dbg">
  <div id="pp-card">
    <div class="pp-head">
      <span class="pp-badge">{$label}</span>
      <button type="button" id="pp-dbg-close" class="pp-close" aria-label="Close">&times;</button>
    </div>
    <div class="pp-main">{$renderMs} <span style="font-size:12px;color:#94a3b8;font-weight:500">render / {$requestMs} total</span></div>
    <div class="pp-sub">
      <span>{$sqlBadge}</span>
      <span>{$peakMb} MB</span>
      <span>{$wireKb} KB</span>
    </div>
    <div class="pp-list">{$rows}</div>
    <a class="pp-link" href="{$profilerHref}" target="_blank" rel="noopener">Open Flame-Chart Profiler &rarr;</a>
  </div>
</div>
<script{$nonceAttr}>
(function(){var b=document.getElementById('pp-dbg-close'),c=document.getElementById('pp-dbg');if(b&&c){b.addEventListener('click',function(){c.remove();});}})();
</script>
HTML;
    }

    /**
     * Render the standalone interactive Flame-Chart Profiler HTML UI served at `/_perf/profiler`.
     */
    public static function renderProfilerPage(?string $nonce = null): string
    {
        $nonceAttr = $nonce !== null && $nonce !== '' ? ' nonce="'.htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8').'"' : '';

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Laravel Page Performance — Flame-Chart Profiler</title>
<style{$nonceAttr}>
*{box-sizing:border-box;margin:0;padding:0}
body{background:#020617;color:#e2e8f0;font-family:ui-sans-serif,system-ui,-apple-system,sans-serif;line-height:1.45;padding:20px}
header{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;margin-bottom:18px;padding-bottom:14px;border-bottom:1px solid #1e293b}
h1{font-size:18px;font-weight:700;color:#f8fafc}
.controls{display:flex;gap:8px;align-items:center}
select,input{background:#0f172a;border:1px solid #334155;color:#f8fafc;border-radius:6px;padding:6px 10px;font-size:12px}
.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin-bottom:18px}
.stat{background:#0f172a;border:1px solid #1e293b;border-radius:10px;padding:12px}
.stat .k{font-size:10px;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8}
.stat .v{font-size:20px;font-weight:700;margin-top:4px;font-variant-numeric:tabular-nums}
.panel{background:#0f172a;border:1px solid #1e293b;border-radius:10px;padding:14px;margin-bottom:16px}
.panel h2{font-size:13px;font-weight:600;color:#cbd5e1;margin-bottom:10px}
#flame{position:relative;overflow-x:auto;min-height:110px;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:11px}
.span{position:absolute;height:22px;line-height:22px;padding:0 6px;border-radius:4px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:#020617;font-weight:600;cursor:pointer;border:1px solid rgba(2,6,23,.35)}
.s-compiled{background:#38bdf8}.s-memoized{background:#34d399}.s-folded{background:#a78bfa}.s-blade{background:#fb923c}
.legend{display:flex;gap:12px;font-size:11px;margin-bottom:10px;color:#94a3b8}
.dot{display:inline-block;width:10px;height:10px;border-radius:3px;margin-right:4px;vertical-align:middle}
table{width:100%;border-collapse:collapse;font-size:12px}
th,td{text-align:left;padding:7px 8px;border-bottom:1px solid #1e293b}
th{color:#94a3b8;font-weight:600;font-size:11px;text-transform:uppercase}
td.num{text-align:right;font-variant-numeric:tabular-nums}
.hints li{margin-left:18px;color:#fbbf24;font-size:12px;margin-bottom:4px}
#detail{margin-top:8px;font-size:12px;color:#94a3b8;min-height:18px}
</style>
</head>
<body>
<header>
  <h1>Page Performance — Unified Blade + SQL + Memory Profiler</h1>
  <div class="controls">
    <select id="trace-select"></select>
    <input id="filter" type="search" placeholder="Filter components…">
  </div>
</header>
<div class="cards" id="stats"></div>
<div class="panel" id="hints-box" style="display:none">
  <h2>Automatic Optimization Hints</h2>
  <ul class="hints" id="hints"></ul>
</div>
<div class="panel">
  <h2>Component Flame Chart</h2>
  <div class="legend">
    <span><i class="dot s-folded"></i>folded</span>
    <span><i class="dot s-memoized"></i>memoized</span>
    <span><i class="dot s-compiled"></i>compiled</span>
    <span><i class="dot s-blade"></i>blade</span>
  </div>
  <div id="flame"></div>
  <div id="detail">Hover or click a span to inspect duration, self-time, strategy, and source file.</div>
</div>
<div class="panel">
  <h2>Slowest Components (by Self Time)</h2>
  <table>
    <thead><tr><th>Component</th><th class="num">Count</th><th>Strategies</th><th class="num">Self Time</th><th class="num">Total Time</th></tr></thead>
    <tbody id="comp-rows"></tbody>
  </table>
</div>
<div class="panel" id="sql-box" style="display:none">
  <h2>Slowest SQL Queries (Normalized, Zero Bindings)</h2>
  <table>
    <thead><tr><th class="num">Runs</th><th class="num">Total</th><th class="num">Max</th><th>Flags</th><th>SQL</th></tr></thead>
    <tbody id="sql-rows"></tbody>
  </table>
</div>
<script{$nonceAttr}>
(function(){
  var current = null;
  function fmt(ms){ if(ms>=1000) return (ms/1000).toFixed(2)+'s'; if(ms>0&&ms<0.01) return (ms*1000).toFixed(1)+'us'; return Number(ms||0).toFixed(2)+'ms'; }
  function esc(s){ return String(s||'').replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];}); }
  function renderTrace(t){
    current = t;
    var q = (document.getElementById('filter').value||'').toLowerCase();
    document.getElementById('stats').innerHTML = [
      ['URL', esc(t.url||'-')],
      ['Blade Render', fmt(t.render_ms||0)],
      ['Total Request', fmt(t.request_ms||0)],
      ['SQL Queries', (t.sql_count||0)+' ('+(t.sql_duplicates||0)+' dup · '+fmt(t.sql_ms||0)+')'],
      ['Peak Memory', Number(t.peak_memory_mb||0).toFixed(1)+' MB'],
      ['HTML Size', ((t.response_bytes||0)/1024).toFixed(1)+' KB raw / '+((t.gzip_bytes||0)/1024).toFixed(1)+' KB gz']
    ].map(function(x){ return '<div class="stat"><div class="k">'+x[0]+'</div><div class="v">'+x[1]+'</div></div>'; }).join('');

    var hints = t.recommendations||[];
    document.getElementById('hints-box').style.display = hints.length ? 'block' : 'none';
    document.getElementById('hints').innerHTML = hints.map(function(h){ return '<li>'+esc(h)+'</li>'; }).join('');

    var entries = (t.entries||[]).filter(function(e){ return !q || (e.name||'').toLowerCase().indexOf(q)!==-1; });
    var maxEnd = entries.reduce(function(m,e){ return Math.max(m, e.end||0); }, 0.01);
    var maxDepth = entries.reduce(function(m,e){ return Math.max(m, e.depth||0); }, 0);
    var flame = document.getElementById('flame');
    flame.style.height = ((maxDepth + 1) * 26 + 10) + 'px';
    flame.innerHTML = entries.map(function(e, i){
      var left = ((e.start||0)/maxEnd)*100;
      var width = Math.max(((e.duration||0)/maxEnd)*100, 0.4);
      var cls = 's-'+(e.strategy||'compiled');
      return '<div class="span '+cls+'" data-i="'+i+'" style="left:'+left.toFixed(3)+'%;width:'+width.toFixed(3)+'%;top:'+((e.depth||0)*26)+'px" title="'+esc(e.name)+' ('+fmt(e.duration)+')">'+esc(e.name)+'</div>';
    }).join('');
    flame.querySelectorAll('.span').forEach(function(el){
      el.addEventListener('mouseenter', function(){
        var e = entries[Number(el.getAttribute('data-i'))];
        document.getElementById('detail').textContent = e.name+' · strategy='+e.strategy+' · total='+fmt(e.duration)+' · self='+fmt(e.self_time)+(e.file?' · '+e.file:'');
      });
    });

    var comps = (t.components||[]).filter(function(c){ return !q || (c.name||'').toLowerCase().indexOf(q)!==-1; });
    document.getElementById('comp-rows').innerHTML = comps.map(function(c){
      var st = Object.keys(c.strategies||{}).map(function(k){ return c.strategies[k]+k[0]; }).join('/');
      return '<tr><td>'+esc(c.name)+'</td><td class="num">'+c.count+'</td><td>'+esc(st)+'</td><td class="num">'+fmt(c.self_time)+'</td><td class="num">'+fmt(c.total_ms)+'</td></tr>';
    }).join('');

    var sqls = (t.sql_queries||[]).filter(function(s){ return !q || (s.sql||'').toLowerCase().indexOf(q)!==-1; });
    document.getElementById('sql-box').style.display = sqls.length ? 'block' : 'none';
    document.getElementById('sql-rows').innerHTML = sqls.map(function(s){
      var fl = (s.flags||[]).join(', ') || '-';
      return '<tr><td class="num">'+(s.runs||0)+'</td><td class="num">'+fmt(s.total_ms)+'</td><td class="num">'+fmt(s.max_ms)+'</td><td>'+esc(fl)+'</td><td><code>'+esc(s.sql)+'</code></td></tr>';
    }).join('');
  }
  function loadTrace(id){
    var url = id ? '/_perf/trace?id='+encodeURIComponent(id) : '/_perf/trace';
    fetch(url).then(function(r){return r.json();}).then(renderTrace);
  }
  fetch('/_perf/traces').then(function(r){return r.json();}).then(function(list){
    var sel = document.getElementById('trace-select');
    sel.innerHTML = (list||[]).map(function(x){
      return '<option value="'+esc(x.id)+'">'+esc(x.url)+' — '+fmt(x.render_ms)+' ('+x.sql_count+' SQL)</option>';
    }).join('');
    var params = new URLSearchParams(window.location.search);
    var requested = params.get('id');
    if(requested){ sel.value = requested; }
    loadTrace(requested || (list[0] && list[0].id));
    sel.addEventListener('change', function(){ loadTrace(sel.value); });
  });
  document.getElementById('filter').addEventListener('input', function(){ if(current) renderTrace(current); });
})();
</script>
</body>
</html>
HTML;
    }

    private static function formatMs(float $ms): string
    {
        if ($ms >= 1000.0) {
            return number_format($ms / 1000.0, 2).'s';
        }

        if ($ms > 0.0 && $ms < 0.01) {
            return number_format($ms * 1000.0, 1).'us';
        }

        return number_format($ms, 2).'ms';
    }
}
