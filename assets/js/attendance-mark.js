document.addEventListener("DOMContentLoaded", () => {
    const button = document.getElementById("markAllPresent");
    const form = document.getElementById("attendanceForm");
    if (!button || !form) return;

    // Only fills rows that have no status yet, so a day already marked is never changed by accident.
    button.addEventListener("click", () => {
        form.querySelectorAll("tbody tr").forEach((row) => {
            const radios = row.querySelectorAll('input[type="radio"]');
            if (![...radios].some((radio) => radio.checked)) {
                const present = row.querySelector('input[value="present"]');
                if (present) present.checked = true;
            }
        });
    });
});
