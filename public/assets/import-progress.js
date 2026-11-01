(() => {
  const root = document.getElementById("import-progress");
  if (!root) return;
  let stopped = false;
  const labels = {
    queued: "Αναμονή εκτέλεσης",
    checking: "Έλεγχος πηγής",
    downloading: "Λήψη",
    verifying: "Έλεγχος ακεραιότητας",
    unpacking: "Αποσυμπίεση",
    reading: "Ανάγνωση",
    restoring: "Άνοιγμα αντιγράφου βάσης",
    mapping: "Αντιστοίχιση",
    validating: "Έλεγχος εγγραφών",
    applying: "Ενημέρωση TALOS",
    ready: "Αναμονή έγκρισης",
    completed: "Ολοκληρώθηκε",
    unchanged: "Χωρίς αλλαγές",
    failed: "Αποτυχία",
    blocked: "Αποκλεισμένη έκδοση",
    needs_bridge: "Αναμονή σύνδεσης μηχανισμού SQL Server",
    needs_mapping: "Αναμονή πρώτης αντιστοίχισης πεδίων BlueByte",
  };
  const list = (selector, rows) => {
    const target = root.querySelector(selector);
    target.replaceChildren();
    rows.forEach((text) => {
      const item = document.createElement("li");
      item.textContent = text;
      target.append(item);
    });
  };
  const poll = async () => {
    if (stopped) return;
    if (document.hidden) {
      setTimeout(poll, 3000);
      return;
    }
    try {
      const response = await fetch(root.dataset.url, {
        credentials: "same-origin",
        cache: "no-store",
        headers: { Accept: "application/json" },
      });
      if (response.status === 403 || response.status === 401) {
        stopped = true;
        throw new Error("Η πρόσβαση έληξε. Ανανεώστε τη σελίδα.");
      }
      if (
        !response.ok ||
        !response.headers.get("content-type")?.includes("application/json")
      )
        throw new Error(
          "Δεν ανανεώθηκε η ένδειξη. Ελέγξτε τη σύνδεση ή ανανεώστε τη σελίδα.",
        );
      const { progress: p, controls } = await response.json();
      if (typeof controls?.schema_download === "boolean") {
        document
          .querySelectorAll("[data-source-schema-download]")
          .forEach((button) => {
            button.hidden = !controls.schema_download;
          });
      }
      if (p?.job_id) {
        root.querySelector("[data-progress-message]").textContent = p.message;
        const meter = root.querySelector("progress");
        if (p.percent === null) meter.removeAttribute("value");
        else meter.value = p.percent;
        meter.hidden =
          (p.terminal && p.stage !== "completed") || p.stage === "queued";
        root.querySelector("[data-progress-count]").textContent = p.total
          ? p.unit === "bytes"
            ? `${(p.done / 1048576).toFixed(1)} / ${(p.total / 1048576).toFixed(1)} MB · ${p.percent}%`
            : `${p.done} / ${p.total} ${p.unit} · ${p.percent}%`
          : labels[p.stage] || p.stage;
        list(
          "[data-progress-events]",
          (p.events || []).map((x) => `${x.at} UTC · ${x.message}`),
        );
        list(
          "[data-progress-history]",
          (p.history || [])
            .slice()
            .reverse()
            .map((x) => `${x.updated_at} UTC · ${x.message}`),
        );
      }
      root.querySelector("[data-progress-connection]").textContent = "";
    } catch (error) {
      root.querySelector("[data-progress-connection]").textContent =
        error.message;
    }
    if (!stopped) setTimeout(poll, 2000);
  };
  poll();
})();
