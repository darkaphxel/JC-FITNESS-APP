// ============================================================
// JC Fitness — percentage labels on every pie / doughnut chart
//
// Draws each slice's share ("32%") on the slice itself. Slices under 4% are
// left unlabelled so text never piles up (their % is still in the tooltip).
// Shares are computed over the VISIBLE slices, so toggling a legend item
// re-labels the rest to add up to 100%.
//
// Loaded in the PM, BA and trainer shells. Chart.js is sometimes loaded
// after this file (or re-loaded by a page), so the plugin is registered
// lazily: every pie/doughnut call site runs
//     if (window.jcRegisterPiePercent) jcRegisterPiePercent();
// right before `new Chart(...)`. Safe to call repeatedly.
// A chart can opt out with options.plugins.jcPiePercent = false.
// ============================================================
(function () {
    var MIN_PCT = 4;

    var plugin = {
        id: 'jcPiePercent',
        afterDatasetsDraw: function (chart, args, opts) {
            var type = chart.config.type;
            if ((type !== 'doughnut' && type !== 'pie') || opts === false) return;
            var ds = chart.data.datasets[0];
            var meta = chart.getDatasetMeta(0);
            if (!ds || !meta || !meta.data.length) return;

            var total = 0;
            ds.data.forEach(function (v, i) { if (chart.getDataVisibility(i)) total += Math.max(0, Number(v) || 0); });
            if (total <= 0) return;

            var ctx = chart.ctx;
            ctx.save();
            ctx.font = '700 11px Inter, system-ui, sans-serif';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillStyle = '#fff';
            // soft dark halo keeps white text readable on light slices too
            ctx.shadowColor = 'rgba(0,0,0,.45)';
            ctx.shadowBlur = 3;
            meta.data.forEach(function (arc, i) {
                if (!chart.getDataVisibility(i) || arc.hidden) return;
                var pct = 100 * Math.max(0, Number(ds.data[i]) || 0) / total;
                if (pct < MIN_PCT) return;
                var pos = arc.tooltipPosition();
                ctx.fillText(Math.round(pct) + '%', pos.x, pos.y);
            });
            ctx.restore();
        }
    };

    /** Registers the plugin on the CURRENT window.Chart (a page may have re-loaded Chart.js). */
    window.jcRegisterPiePercent = function () {
        var C = window.Chart;
        if (!C || !C.register || C.__jcPiePercent) return;
        C.register(plugin);
        C.__jcPiePercent = true;
    };

    /** "12.3%" share of total — for tooltips. */
    window.jcPct = function (value, total) {
        return total > 0 ? (100 * value / total).toFixed(1) + '%' : '—';
    };

    window.jcRegisterPiePercent();
})();
