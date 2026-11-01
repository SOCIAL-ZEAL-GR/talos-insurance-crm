/* DOM-level regression: asynchronous discovery reveals the existing third action. */
const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");
const path = require("node:path");
const fields = new Map();
for (const selector of [
  "[data-progress-message]",
  "progress",
  "[data-progress-count]",
  "[data-progress-events]",
  "[data-progress-history]",
  "[data-progress-connection]",
]) {
  fields.set(selector, {
    textContent: "",
    hidden: false,
    replaceChildren() {},
    append() {},
    removeAttribute() {},
  });
}
const button = { hidden: true };
const timers = [];
let response = {
  progress: {
    job_id: "fixture",
    stage: "needs_mapping",
    terminal: true,
    percent: null,
    message: "Mapping required",
  },
  controls: { schema_download: true },
};
const root = {
  dataset: { url: "/index.php?page=import-progress" },
  querySelector: (selector) => fields.get(selector),
};
vm.runInNewContext(
  fs.readFileSync(
    path.join(__dirname, "../public/assets/import-progress.js"),
    "utf8",
  ),
  {
    document: {
      hidden: false,
      getElementById: () => root,
      createElement: () => ({}),
      querySelectorAll: () => [button],
    },
    fetch: async () => ({
      ok: true,
      status: 200,
      headers: { get: () => "application/json" },
      json: async () => response,
    }),
    setTimeout: (callback) => timers.push(callback),
  },
);
(async () => {
  await new Promise(setImmediate);
  assert.equal(button.hidden, false);
  assert.match(
    fields.get("[data-progress-count]").textContent,
    /αντιστοίχισης/,
  );
  assert.equal(fields.get("progress").hidden, true);
  response = {
    progress: {
      job_id: "fixture",
      stage: "queued",
      terminal: false,
      percent: null,
      message: "Queued",
    },
    controls: { schema_download: false },
  };
  await timers.shift()();
  assert.equal(button.hidden, true);
  response = {
    progress: {
      job_id: "fixture",
      stage: "needs_mapping",
      terminal: true,
      percent: null,
      message: "New schema ready",
    },
    controls: { schema_download: true },
  };
  await timers.shift()();
  assert.equal(button.hidden, false);
  assert.equal(
    fields.get("[data-progress-message]").textContent,
    "New schema ready",
  );
  console.log(
    "PASS asynchronous schema availability, mapping label, hidden wait meter, requeue hides stale action",
  );
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
