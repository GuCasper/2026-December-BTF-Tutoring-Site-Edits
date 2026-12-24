(function () {
  const database = window.__bridgeBoardDatabase;
  const core = window.BridgeRandomBoards;
  const countInput = document.getElementById("training-deal-count");
  const decrement = document.getElementById("training-count-down");
  const increment = document.getElementById("training-count-up");
  const generateButton = document.getElementById("generate-training-set");
  const downloadLinButton = document.getElementById("download-training-lin");
  const downloadPdfButton = document.getElementById("download-training-pdf");
  const status = document.getElementById("training-generator-status");
  const progressFill = document.getElementById("training-progress-fill");
  const progressLabel = document.getElementById("training-progress-label");
  const databaseCount = document.getElementById("training-database-count");
  const selectionCount = document.getElementById("training-selection-count");
  const levelInputs = Array.from(document.querySelectorAll('input[name="training-level"]'));
  let selection = [];
  let difficultyCatalog = null;
  const historyStorageKey = "bridge-training-board-history-v4";
  const historyWindowMs = 30 * 24 * 60 * 60 * 1000;
  let recentHistory = [];

  function number(value) {
    return new Intl.NumberFormat("en-CA").format(value);
  }

  function setStatus(message, isError) {
    status.textContent = message;
    status.classList.toggle("error", Boolean(isError));
  }

  function setProgress(percent, label) {
    const value = Math.max(0, Math.min(100, Math.round(percent)));
    progressFill.style.width = value + "%";
    progressLabel.textContent = label ? `${value}% · ${label}` : `${value}%`;
  }

  function nextFrame() {
    return new Promise((resolve) => window.requestAnimationFrame(() => resolve()));
  }

  function compactDate() {
    const now = new Date();
    return `${now.getFullYear()}${String(now.getMonth() + 1).padStart(2, "0")}${String(now.getDate()).padStart(2, "0")}`;
  }

  function fileName(extension) {
    const profile = selectedProfile();
    const label = core.difficultyProfiles[profile]?.label || "Training";
    return `Bridge Training Boards ${label} ${compactDate()} ${selection.length}bds.${extension}`;
  }

  function downloadBlob(data, type, name) {
    const url = URL.createObjectURL(new Blob([data], { type }));
    const link = document.createElement("a");
    link.href = url;
    link.download = name;
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  function selectedCount() {
    const value = Number(countInput.value);
    const maximum = core.profileCapacity(difficultyCatalog, selectedProfile());
    if (!Number.isInteger(value) || value < 1 || value > maximum) {
      throw new Error(`Choose between 1 and ${number(maximum)} deals for this level.`);
    }
    return value;
  }

  function setCount(value) {
    const maximum = core.profileCapacity(difficultyCatalog, selectedProfile());
    countInput.max = String(maximum);
    countInput.value = Math.max(1, Math.min(maximum, Number(value) || 1));
  }

  function selectedProfile() {
    return levelInputs.find((input) => input.checked)?.value || "world-class";
  }

  function selectionMix(records) {
    return records.reduce((counts, record) => {
      const level = String(record.difficulty || "").toLowerCase();
      if (Object.prototype.hasOwnProperty.call(counts, level)) counts[level] += 1;
      return counts;
    }, { hard: 0, normal: 0, easy: 0 });
  }

  function profileLabel() {
    return core.difficultyProfiles[selectedProfile()]?.label || "Training";
  }

  function describeMix(counts) {
    return ["hard", "normal", "easy"]
      .filter((level) => counts[level])
      .map((level) => `${counts[level]} ${level[0].toUpperCase()}${level.slice(1)}`)
      .join(" + ");
  }

  function loadRecentHistory() {
    try {
      const saved = JSON.parse(window.localStorage.getItem(historyStorageKey) || "null");
      if (!Array.isArray(saved)) return [];
      const cutoff = Date.now() - historyWindowMs;
      return saved.filter((entry) => entry
        && typeof entry.deal === "string"
        && Number.isFinite(entry.usedAt)
        && entry.usedAt >= cutoff);
    } catch (error) {
      return [];
    }
  }

  function usedDealSet() {
    return new Set(recentHistory.map((entry) => entry.deal));
  }

  function rememberSelection(records) {
    const now = Date.now();
    const cutoff = now - historyWindowMs;
    const updated = new Map(recentHistory
      .filter((entry) => entry.usedAt >= cutoff)
      .map((entry) => [entry.deal, entry.usedAt]));
    records.forEach((record) => updated.set(record.d, now));
    recentHistory = Array.from(updated, ([deal, usedAt]) => ({ deal, usedAt }));
    try {
      window.localStorage.setItem(historyStorageKey, JSON.stringify(recentHistory));
    } catch (error) {
      // Private browsing or local file policies may disable persistent storage.
    }
  }

  function resetSelectionForLevel() {
    selection = [];
    selectionCount.textContent = "0";
    downloadLinButton.disabled = true;
    downloadPdfButton.disabled = true;
    setCount(countInput.value);
    setProgress(0, "Ready");
    setStatus(`${profileLabel()}: choose the number of deals, then generate your set.`);
  }

  async function generate() {
    try {
      const count = selectedCount();
      generateButton.disabled = true;
      downloadLinButton.disabled = true;
      downloadPdfButton.disabled = true;
      setStatus("Selecting championship deals...");
      setProgress(18, "Sampling");
      await nextFrame();
      selection = core.randomProfileSample(difficultyCatalog, count, selectedProfile(), usedDealSet(), window.crypto);
      rememberSelection(selection);
      const championships = new Set(selection.map((record) => record.t)).size;
      const mix = selectionMix(selection);
      selectionCount.textContent = number(selection.length);
      setProgress(100, "Ready");
      setStatus(`${profileLabel()}: ${describeMix(mix)} from ${championships} championship${championships === 1 ? "" : "s"}; no board repeated within 30 days.`);
      downloadLinButton.disabled = false;
      downloadPdfButton.disabled = false;
    } catch (error) {
      selection = [];
      selectionCount.textContent = "0";
      setProgress(0, "Stopped");
      setStatus(error.message || "Could not generate this training set.", true);
    } finally {
      generateButton.disabled = false;
    }
  }

  if (!database || !core || !Array.isArray(database.boards) || typeof core.assessDifficulty !== "function") {
    setStatus("The championship board database could not be loaded.", true);
    generateButton.disabled = true;
    return;
  }

  difficultyCatalog = core.assessDifficulty(database.boards);
  recentHistory = loadRecentHistory();
  setCount(Math.min(16, database.uniqueBoardCount));
  databaseCount.textContent = number(database.uniqueBoardCount);
  selectionCount.textContent = "0";
  setProgress(0, "Ready");
  setStatus(`${number(database.uniqueBoardCount)} deals assessed across ${database.tournaments.length} championships; recent boards are excluded for 30 days.`);

  decrement.addEventListener("click", () => setCount(Number(countInput.value) - 1));
  increment.addEventListener("click", () => setCount(Number(countInput.value) + 1));
  document.querySelectorAll("[data-training-count]").forEach((button) => {
    button.addEventListener("click", () => setCount(button.dataset.trainingCount));
  });
  countInput.addEventListener("keydown", (event) => {
    if (event.key === "Enter") generate();
  });
  countInput.addEventListener("change", () => setCount(countInput.value));
  levelInputs.forEach((input) => input.addEventListener("change", resetSelectionForLevel));
  generateButton.addEventListener("click", generate);

  downloadLinButton.addEventListener("click", () => {
    try {
      const lin = core.buildLin(selection);
      downloadBlob(lin, "application/octet-stream", fileName("lin"));
      setStatus(`Downloaded ${fileName("lin")}.`);
    } catch (error) {
      setStatus(error.message || "Could not create the LIN file.", true);
    }
  });

  downloadPdfButton.addEventListener("click", async () => {
    try {
      downloadPdfButton.disabled = true;
      setStatus("Rendering the PDF hand record with DDS analysis...");
      setProgress(32, "Rendering PDF");
      await nextFrame();
      const pdf = core.buildPdf(selection, database.tournaments);
      setProgress(100, "Downloaded");
      downloadBlob(pdf, "application/pdf", fileName("pdf"));
      setStatus(`Downloaded ${fileName("pdf")}.`);
    } catch (error) {
      setProgress(0, "Stopped");
      setStatus(error.message || "Could not create the PDF file.", true);
    } finally {
      downloadPdfButton.disabled = selection.length === 0;
    }
  });
}());
