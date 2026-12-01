// Draws the oversight charts. Each <canvas data-chart="{json}"> carries its own data: type (line, bar, pie),
// labels, datasets [{label, data}], unit, horizontal, compare. Every chart can also be shown as a table.
document.addEventListener("DOMContentLoaded", () => {
    const palette = ["#2f6fed", "#f08a24", "#2fa36b", "#d6455d", "#8b5cf6", "#14a3b8", "#b0a030", "#7a869a"];
    const style = getComputedStyle(document.body);
    const textColour = style.color || "#333";
    const gridColour = "rgba(128, 128, 128, 0.2)";

    const format = (value, unit) => (value === null || value === undefined ? "–" : Number(value).toLocaleString() + (unit || ""));

    /* ---------- Table view ---------- */

    function buildTable(config) {
        const table = document.createElement("table");
        table.className = "table table-sm align-middle mb-0";
        const head = table.createTHead().insertRow();
        ["", ...config.datasets.map((d) => d.label)].forEach((text) => {
            const th = document.createElement("th");
            th.scope = "col";
            th.textContent = text;
            head.appendChild(th);
        });
        const body = table.createTBody();
        config.labels.forEach((label, i) => {
            const row = body.insertRow();
            const th = document.createElement("th");
            th.scope = "row";
            th.className = "fw-normal";
            th.textContent = label;
            row.appendChild(th);
            config.datasets.forEach((d) => {
                row.insertCell().textContent = format(d.data[i], config.unit);
            });
        });
        return table;
    }

    document.querySelectorAll("[data-chart-table]").forEach((button) => {
        const card = button.closest(".card-body");
        const canvas = card.querySelector("canvas[data-chart]");
        const box = card.querySelector(".chart-box");
        const holder = card.querySelector(".chart-table");
        if (!canvas || !holder) return;

        button.addEventListener("click", () => {
            const showTable = holder.hidden;
            if (showTable && !holder.firstChild) holder.appendChild(buildTable(JSON.parse(canvas.dataset.chart)));
            holder.hidden = !showTable;
            box.hidden = showTable;
            button.textContent = showTable ? "Chart" : "Table";
            button.setAttribute("aria-pressed", String(showTable));
        });
    });

    if (!window.Chart) {
        // The chart library did not load (offline or blocked): show every table instead.
        document.querySelectorAll("canvas[data-chart]").forEach((canvas) => {
            const card = canvas.closest(".card-body");
            const holder = card.querySelector(".chart-table");
            holder.appendChild(buildTable(JSON.parse(canvas.dataset.chart)));
            holder.hidden = false;
            canvas.closest(".chart-box").hidden = true;
            const button = card.querySelector("[data-chart-table]");
            if (button) button.hidden = true;
        });
        return;
    }

    Chart.defaults.color = textColour;
    Chart.defaults.font.family = style.fontFamily;

    /* ---------- Charts ---------- */

    function lineChart(canvas, config) {
        new Chart(canvas, {
            type: "line",
            data: {
                labels: config.labels,
                datasets: config.datasets.map((d, i) => ({
                    label: d.label, data: d.data, borderColor: palette[i], backgroundColor: palette[i] + "22",
                    borderDash: i === 1 ? [6, 4] : [], tension: 0.25, pointRadius: 3, fill: i === 0 && config.datasets.length === 1, spanGaps: false,
                })),
            },
            options: {
                responsive: true, maintainAspectRatio: false, interaction: { mode: "index", intersect: false },
                plugins: {
                    legend: { display: config.datasets.length > 1, position: "bottom" },
                    tooltip: { callbacks: { label: (ctx) => ctx.dataset.label + ": " + format(ctx.parsed.y, config.unit) } },
                },
                scales: {
                    x: { grid: { display: false } },
                    y: { beginAtZero: true, suggestedMax: config.unit === "%" ? 100 : undefined, grid: { color: gridColour }, ticks: { callback: (v) => format(v, config.unit) } },
                },
            },
        });
    }

    function barChart(canvas, config) {
        const horizontal = config.horizontal;
        const single = config.datasets.length === 1;
        new Chart(canvas, {
            type: "bar",
            data: {
                labels: config.labels,
                datasets: config.datasets.map((d, i) => ({ label: d.label, data: d.data, backgroundColor: palette[i], borderRadius: 3 })),
            },
            options: {
                indexAxis: horizontal ? "y" : "x", responsive: true, maintainAspectRatio: false,
                plugins: {
                    legend: { display: !single, position: "bottom" },
                    tooltip: { callbacks: { label: (ctx) => ctx.dataset.label + ": " + format(horizontal ? ctx.parsed.x : ctx.parsed.y, config.unit) } },
                },
                scales: {
                    [horizontal ? "y" : "x"]: { grid: { display: false } },
                    [horizontal ? "x" : "y"]: { beginAtZero: true, suggestedMax: config.unit === "%" ? 100 : undefined, grid: { color: gridColour }, ticks: { precision: 0, callback: (v) => format(v, config.unit) } },
                },
            },
        });
    }

    // One doughnut per dataset: a comparison shows two side by side, each titled, with the same colour per slice.
    function pieChart(canvas, config) {
        const colours = config.labels.map((_, i) => palette[i % palette.length]);
        const make = (target, dataset) => new Chart(target, {
            type: "doughnut",
            data: { labels: config.labels, datasets: [{ data: dataset.data, backgroundColor: colours, borderColor: style.backgroundColor || "#fff", borderWidth: 2 }] },
            options: {
                responsive: true, maintainAspectRatio: false, cutout: "55%",
                plugins: {
                    legend: { position: "bottom" },
                    tooltip: { callbacks: { label: (ctx) => {
                        const total = ctx.dataset.data.reduce((a, b) => a + (Number(b) || 0), 0);
                        return ctx.label + ": " + ctx.parsed.toLocaleString() + (total ? " (" + Math.round((ctx.parsed / total) * 100) + "%)" : "");
                    } } },
                },
            },
        });

        if (config.datasets.length < 2) {
            make(canvas, config.datasets[0]);
            return;
        }

        const box = canvas.parentElement;
        box.classList.add("chart-pair");
        box.replaceChildren();
        config.datasets.forEach((dataset) => {
            const cell = document.createElement("figure");
            cell.className = "chart-pair-cell";
            const caption = document.createElement("figcaption");
            caption.className = "small fw-semibold text-center";
            caption.textContent = dataset.label;
            const wrap = document.createElement("div");
            wrap.className = "chart-pair-canvas";
            const target = document.createElement("canvas");
            target.setAttribute("role", "img");
            target.setAttribute("aria-label", config.title + ": " + dataset.label);
            wrap.appendChild(target);
            cell.append(caption, wrap);
            box.appendChild(cell);
            make(target, dataset);
        });
    }

    document.querySelectorAll("canvas[data-chart]").forEach((canvas) => {
        const config = JSON.parse(canvas.dataset.chart);
        if (config.type === "line") lineChart(canvas, config);
        else if (config.type === "bar") barChart(canvas, config);
        else if (config.type === "pie") pieChart(canvas, config);
    });
});