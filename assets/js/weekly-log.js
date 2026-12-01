document.addEventListener("DOMContentLoaded", () => {
    const form = document.getElementById("weeklyLogForm");
    if (!form) return;

    // Submitting a week locks it, so ask once.
    form.addEventListener("submit", (event) => {
        const button = event.submitter;
        if (button && button.value === "submit_log" && !window.confirm("Submit this week's log? You cannot change it afterwards unless your supervisor returns it.")) {
            event.preventDefault();
        }
    });

    // Warn before leaving with unsaved changes.
    let dirty = false;
    form.addEventListener("input", () => { dirty = true; });
    form.addEventListener("submit", () => { dirty = false; });
    window.addEventListener("beforeunload", (event) => {
        if (dirty) { event.preventDefault(); event.returnValue = ""; }
    });
});
