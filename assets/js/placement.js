document.addEventListener("DOMContentLoaded", () => {
    const start = document.getElementById("start");
    const weeks = document.getElementById("weeks");
    if (!start || !weeks) return;

    // Each supervisor's load depends on the dates, so reload the page with the new dates to refresh the counts.
    const refresh = () => {
        if (!start.value) return;
        const url = new URL(window.location.href);
        url.searchParams.set("start", start.value);
        url.searchParams.set("weeks", weeks.value);
        window.location.href = url.toString();
    };

    start.addEventListener("change", refresh);
    weeks.addEventListener("change", refresh);
});