(function (root, factory) {
  const api = factory();
  if (typeof module === "object" && module.exports) module.exports = api;
  if (root) root.BridgeRandomBoards = api;
}(typeof window !== "undefined" ? window : globalThis, function () {
  const suits = ["S", "H", "D", "C"];
  const seatOrder = ["S", "W", "N", "E"];
  const ranks = "AKQJT98765432";
  const hcp = { A: 4, K: 3, Q: 2, J: 1 };
  const difficultyAssessmentVersion = "bridge-hand-structure-v2";
  const difficultyProfiles = {
    "world-class": { label: "World Class", mix: { hard: 1 } },
    expert: { label: "Expert", mix: { hard: 0.5, normal: 0.5 } },
    fun: { label: "Fun", mix: { normal: 0.5, easy: 0.5 } },
  };

  function parseHand(value) {
    const hand = { S: "", H: "", D: "", C: "" };
    let activeSuit = null;
    for (const char of String(value || "").toUpperCase()) {
      if (suits.includes(char)) activeSuit = char;
      else if (activeSuit && ranks.includes(char)) hand[activeSuit] += char;
    }
    return hand;
  }

  function handToLin(hand) {
    return suits.map((suit) => suit + hand[suit]).join("");
  }

  function handToPbn(hand) {
    return suits.map((suit) => hand[suit] || "-").join(".");
  }

  function parseBoard(record) {
    if (!record || !/^[1-4]/.test(record.d || "")) throw new Error("Invalid training-board deal.");
    const parts = record.d.slice(1).split(",");
    if (parts.length !== 4) throw new Error("Training-board deal must contain four hands.");
    const hands = {};
    seatOrder.forEach((seat, index) => { hands[seat] = parseHand(parts[index]); });
    return {
      dealerCode: record.d[0],
      dealer: { 1: "S", 2: "W", 3: "N", 4: "E" }[record.d[0]],
      vulnerability: { n: "NS", e: "EW", b: "Both", "0": "None" }[record.v] || "None",
      vulnerabilityCode: ["n", "e", "b"].includes(record.v) ? record.v : "0",
      hands,
      tournamentIndex: Number(record.t) || 0,
    };
  }

  function handHcp(hand) {
    return suits.reduce((total, suit) => total + [...hand[suit]].reduce((sum, rank) => sum + (hcp[rank] || 0), 0), 0);
  }

  function partnershipFits(hands, first, second) {
    return suits.map((suit) => hands[first][suit].length + hands[second][suit].length);
  }

  function difficultyScore(record) {
    const board = parseBoard(record);
    const handPoints = {};
    const handControls = {};
    let shapeScore = 0;

    seatOrder.forEach((seat) => {
      const hand = board.hands[seat];
      const lengths = suits.map((suit) => hand[suit].length);
      const longest = Math.max(...lengths);
      const voids = lengths.filter((length) => length === 0).length;
      const singletons = lengths.filter((length) => length === 1).length;
      const doubletons = lengths.filter((length) => length === 2).length;
      handPoints[seat] = handHcp(hand);
      handControls[seat] = suits.reduce((total, suit) => total + [...hand[suit]].reduce((sum, rank) => sum + (rank === "A" ? 2 : rank === "K" ? 1 : 0), 0), 0);
      shapeScore += Math.max(0, longest - 5) * 2.7;
      shapeScore += voids * 3.8 + singletons * 1.9 + doubletons * 0.35;
      if (longest >= 7 && voids + singletons >= 2) shapeScore += 2.5;
    });

    const nsPoints = handPoints.N + handPoints.S;
    const ewPoints = handPoints.E + handPoints.W;
    const pointDifference = Math.abs(nsPoints - ewPoints);
    const nsFits = partnershipFits(board.hands, "N", "S");
    const ewFits = partnershipFits(board.hands, "E", "W");
    const fitLengths = [...nsFits, ...ewFits].filter((length) => length >= 8);
    const nsHasFit = nsFits.some((length) => length >= 8);
    const ewHasFit = ewFits.some((length) => length >= 8);
    const competitiveScore = Math.max(0, 19 - pointDifference) * 1.25
      + (nsPoints >= 18 && ewPoints >= 18 ? 3.5 : 0);
    const fitScore = fitLengths.reduce((total, length) => total + (length - 7) * 2.1, 0)
      + (nsHasFit && ewHasFit ? 6 : 0)
      + (fitLengths.length > 2 ? 3 : 0);
    const noFitJudgement = fitLengths.length === 0 && pointDifference <= 7 ? 4.8 : 0;
    const slamDecision = [nsPoints, ewPoints].reduce((total, points) => total + (points >= 27 && points <= 35 ? 4.6 : 0), 0);
    const sharedDecisions = Object.values(handPoints).filter((points) => points >= 7 && points <= 15).length * 0.85
      + Object.values(handControls).filter((controls) => controls >= 2 && controls <= 4).length * 0.35;
    const oneSidedAdjustment = Math.max(0, pointDifference - 12) * 0.7;

    return Number((shapeScore + competitiveScore + fitScore + noFitJudgement + slamDecision + sharedDecisions - oneSidedAdjustment).toFixed(3));
  }

  function assessDifficulty(records) {
    if (!Array.isArray(records) || records.length < 3) throw new Error("At least three deals are required for difficulty assessment.");
    const scored = records.map((record, index) => ({
      record,
      index,
      score: difficultyScore(record),
    })).sort((first, second) => second.score - first.score
      || String(first.record.d).localeCompare(String(second.record.d))
      || String(first.record.s).localeCompare(String(second.record.s))
      || first.index - second.index);
    const hardCount = Math.ceil(scored.length / 3);
    const normalCount = Math.ceil((scored.length - hardCount) / 2);
    const ranked = scored.map((item, index) => ({
      ...item.record,
      difficulty: index < hardCount ? "Hard" : index < hardCount + normalCount ? "Normal" : "Easy",
      difficultyScore: item.score,
    }));
    const pools = {
      hard: ranked.filter((record) => record.difficulty === "Hard"),
      normal: ranked.filter((record) => record.difficulty === "Normal"),
      easy: ranked.filter((record) => record.difficulty === "Easy"),
    };
    return {
      boards: ranked,
      pools,
      counts: { hard: pools.hard.length, normal: pools.normal.length, easy: pools.easy.length },
    };
  }

  function randomSample(records, count, cryptoObject) {
    const requested = Number(count);
    if (!Number.isInteger(requested) || requested < 1 || requested > records.length) {
      throw new Error(`Choose between 1 and ${records.length} deals.`);
    }
    const indexes = records.map((_, index) => index);
    const random = () => {
      if (cryptoObject && typeof cryptoObject.getRandomValues === "function") {
        const value = new Uint32Array(1);
        cryptoObject.getRandomValues(value);
        return value[0] / 4294967296;
      }
      return Math.random();
    };
    for (let index = indexes.length - 1; index > indexes.length - 1 - requested; index -= 1) {
      const swapIndex = Math.floor(random() * (index + 1));
      [indexes[index], indexes[swapIndex]] = [indexes[swapIndex], indexes[index]];
    }
    return indexes.slice(indexes.length - requested).map((index) => records[index]);
  }

  function isoWeekKey(value) {
    const supplied = value === undefined ? new Date() : new Date(value);
    if (Number.isNaN(supplied.getTime())) throw new Error("Invalid training-set date.");
    const date = new Date(Date.UTC(supplied.getUTCFullYear(), supplied.getUTCMonth(), supplied.getUTCDate()));
    const day = date.getUTCDay() || 7;
    date.setUTCDate(date.getUTCDate() + 4 - day);
    const year = date.getUTCFullYear();
    const yearStart = new Date(Date.UTC(year, 0, 1));
    const week = Math.ceil((((date - yearStart) / 86400000) + 1) / 7);
    return `${year}-W${String(week).padStart(2, "0")}`;
  }

  function hashSeed(value) {
    let hash = 2166136261;
    for (const char of String(value)) {
      hash ^= char.charCodeAt(0);
      hash = Math.imul(hash, 16777619);
    }
    return hash >>> 0;
  }

  function seededRandom(seed) {
    let state = seed >>> 0;
    return function next() {
      state += 0x6D2B79F5;
      let value = state;
      value = Math.imul(value ^ (value >>> 15), value | 1);
      value ^= value + Math.imul(value ^ (value >>> 7), value | 61);
      return ((value ^ (value >>> 14)) >>> 0) / 4294967296;
    };
  }

  function seededOrder(length, seedValue) {
    const indexes = Array.from({ length }, (_, index) => index);
    const random = seededRandom(hashSeed(seedValue));
    for (let index = indexes.length - 1; index > 0; index -= 1) {
      const swapIndex = Math.floor(random() * (index + 1));
      [indexes[index], indexes[swapIndex]] = [indexes[swapIndex], indexes[index]];
    }
    return indexes;
  }

  function weeklySample(records, count, value, seedKey) {
    const requested = Number(count);
    if (!Number.isInteger(requested) || requested < 1 || requested > records.length) {
      throw new Error(`Choose between 1 and ${records.length} deals.`);
    }

    const date = value === undefined ? new Date() : new Date(value);
    if (Number.isNaN(date.getTime())) throw new Error("Invalid training-set date.");
    const utcDay = Date.UTC(date.getUTCFullYear(), date.getUTCMonth(), date.getUTCDate());
    const dayFromMonday = (date.getUTCDay() + 6) % 7;
    const monday = utcDay - (dayFromMonday * 86400000);
    const weekSerial = Math.floor(monday / 604800000);
    const order = seededOrder(records.length, `${records.length}|${seedKey || "bridge-training-weekly-v2"}`);
    const start = ((weekSerial * requested) % records.length + records.length) % records.length;
    return Array.from({ length: requested }, (_, offset) => records[order[(start + offset) % records.length]]);
  }

  function profileAllocation(count, profileName) {
    const requested = Number(count);
    if (!Number.isInteger(requested) || requested < 1) throw new Error("Choose at least one deal.");
    if (profileName === "world-class") return { hard: requested, normal: 0, easy: 0 };
    if (profileName === "expert") return { hard: Math.ceil(requested / 2), normal: Math.floor(requested / 2), easy: 0 };
    if (profileName === "fun") return { hard: 0, normal: Math.ceil(requested / 2), easy: Math.floor(requested / 2) };
    throw new Error("Choose a valid training level.");
  }

  function profileCapacity(catalog, profileName) {
    if (!catalog?.counts) return 0;
    if (profileName === "world-class") return catalog.counts.hard;
    if (profileName === "expert") return (2 * Math.min(catalog.counts.hard, catalog.counts.normal)) + (catalog.counts.hard > catalog.counts.normal ? 1 : 0);
    if (profileName === "fun") return (2 * Math.min(catalog.counts.normal, catalog.counts.easy)) + (catalog.counts.normal > catalog.counts.easy ? 1 : 0);
    return 0;
  }

  function weeklyProfileSample(catalog, count, profileName, value) {
    const requested = Number(count);
    const capacity = profileCapacity(catalog, profileName);
    if (!Number.isInteger(requested) || requested < 1 || requested > capacity) {
      throw new Error(`Choose between 1 and ${capacity} deals for this level.`);
    }
    const allocation = profileAllocation(requested, profileName);
    let selected = [];
    Object.entries(allocation).forEach(([level, amount]) => {
      if (!amount) return;
      selected = selected.concat(weeklySample(catalog.pools[level], amount, value, `bridge-training-${profileName}-${level}-v1`));
    });
    const mixOrder = seededOrder(selected.length, `${isoWeekKey(value)}|${profileName}|${requested}|difficulty-mix-v1`);
    return mixOrder.map((index) => selected[index]);
  }

  function randomProfileSample(catalog, count, profileName, excludedDeals, cryptoObject) {
    const requested = Number(count);
    const capacity = profileCapacity(catalog, profileName);
    if (!Number.isInteger(requested) || requested < 1 || requested > capacity) {
      throw new Error(`Choose between 1 and ${capacity} deals for this level.`);
    }
    const allocation = profileAllocation(requested, profileName);
    const excluded = excludedDeals instanceof Set ? excludedDeals : new Set(excludedDeals || []);
    let selected = [];

    Object.entries(allocation).forEach(([level, amount]) => {
      if (!amount) return;
      const pool = catalog.pools[level];
      const fresh = pool.filter((record) => !excluded.has(record.d));
      const freshCount = Math.min(amount, fresh.length);
      const levelSelection = freshCount ? randomSample(fresh, freshCount, cryptoObject) : [];
      if (levelSelection.length < amount) {
        const alreadySelected = new Set(levelSelection.map((record) => record.d));
        const recycled = pool.filter((record) => !alreadySelected.has(record.d));
        levelSelection.push(...randomSample(recycled, amount - levelSelection.length, cryptoObject));
      }
      selected.push(...levelSelection);
    });

    return randomSample(selected, selected.length, cryptoObject);
  }

  function escapeLinText(value) {
    return String(value || "Championship archive")
      .replace(/[|\r\n]+/g, " ")
      .replace(/\s+/g, " ")
      .trim();
  }

  function buildLin(records) {
    if (!records.length) throw new Error("Generate a training set first.");
    return records.map((record, index) => {
      const board = parseBoard(record);
      const deal = board.dealerCode + seatOrder.slice(0, 3).map((seat) => handToLin(board.hands[seat])).join(",");
      const number = index + 1;
      const source = escapeLinText(record.s);
      const difficulty = escapeLinText(record.difficulty || "Assessed");
      return `qx|o${number}|md|${deal}|rh||ah|Board ${number}|sv|${board.vulnerabilityCode}|nt|Board Difficulty: ${difficulty}; Source: ${source}|pg||`;
    }).join("\n") + "\n";
  }

  function ddsPbn(record) {
    const board = parseBoard(record);
    return `N:${["N", "E", "S", "W"].map((seat) => handToPbn(board.hands[seat])).join(" ")}`;
  }

  function escapePdfText(value) {
    return String(value || "").replace(/\\/g, "\\\\").replace(/\(/g, "\\(").replace(/\)/g, "\\)");
  }

  function textCommand(x, y, size, value, bold) {
    return `BT /${bold ? "F2" : "F1"} ${size} Tf 1 0 0 1 ${x} ${y} Tm (${escapePdfText(value)}) Tj ET\n`;
  }

  function handCommands(x, y, seat, hand, compact) {
    const labelSize = compact ? 6.5 : 10;
    const suitSize = compact ? 5.6 : 9;
    const lineGap = compact ? 8 : 13;
    let commands = textCommand(x, y, labelSize, seat, true);
    suits.forEach((suit, index) => {
      commands += textCommand(x, y - lineGap - (index * lineGap), suitSize, `${suit}: ${hand[suit] || "-"}`, false);
    });
    return commands;
  }

  function sourceLines(value) {
    const words = String(value || "Championship board").split(/\s+/);
    const lines = [""];
    words.forEach((word) => {
      const candidate = lines[lines.length - 1] ? `${lines[lines.length - 1]} ${word}` : word;
      if (candidate.length > 38 && lines.length === 1) lines.push(word);
      else if (candidate.length > 38) lines[1] = `${lines[1]} ${word}`.trim();
      else lines[lines.length - 1] = candidate;
    });
    return lines;
  }

  function ddsCommands(dds, x, yTop, width) {
    if (!dds?.resTable || !Array.isArray(dds.resTable)) return "";
    const strains = [4, 0, 1, 2, 3];
    const labels = ["NT", "S", "H", "D", "C"];
    const seats = ["N", "E", "S", "W"];
    const tableX = x + (width / 2) - 36;
    let commands = textCommand(tableX, yTop - 132, 5.5, "DDS maximum tricks", true);
    commands += textCommand(tableX, yTop - 139, 5.2, `     ${labels.join("  ")}`, false);
    seats.forEach((seat, seatIndex) => {
      const values = strains.map((strain) => dds.resTable[strain]?.[seatIndex]);
      if (values.every((value) => Number.isInteger(value) && value >= 0 && value <= 13)) {
        commands += textCommand(tableX, yTop - 146 - (seatIndex * 7), 5.2, `${seat}    ${values.map((value) => String(value).padStart(2, " ")).join(" ")}`, false);
      }
    });
    return commands;
  }

  function boardCommands(record, number, x, yTop, width, height, tournaments, ddsByDeal) {
    const board = parseBoard(record);
    const source = record.s || tournaments?.[board.tournamentIndex]?.short || "Championship board";
    const sourceText = sourceLines(source);
    const bottom = yTop - height;
    const center = x + (width / 2);
    let commands = "0.72 w 0.78 0.79 0.82 RG\n";
    commands += `${x} ${bottom} ${width} ${height} re S\n`;
    commands += textCommand(x + 7, yTop - 14, 9, `Board ${number}`, true);
    commands += textCommand(x + 54, yTop - 13, 5.1, sourceText[0], false);
    if (sourceText[1]) commands += textCommand(x + 54, yTop - 20, 5.1, sourceText[1], false);
    commands += textCommand(x + 54, yTop - 27, 5.3, `${record.difficulty || "Assessed"} - ${board.dealer}/${board.vulnerability}`, false);
    commands += handCommands(center - 27, yTop - 42, "North", board.hands.N, true);
    commands += handCommands(x + 7, yTop - 89, "West", board.hands.W, true);
    commands += handCommands(x + width - 58, yTop - 89, "East", board.hands.E, true);
    commands += ddsCommands(ddsByDeal?.[record.d] || record.dds, x, yTop, width);
    commands += handCommands(center - 27, bottom + 44, "South", board.hands.S, true);
    return commands;
  }

  function pageContent(records, startIndex, tournaments, ddsByDeal) {
    let content = "1 J 1 j\n";
    content += textCommand(24, 776, 9, "Bridge the Future Tutoring - Customized Championship Training Boards", true);
    records.forEach((record, index) => {
      const row = Math.floor(index / 3);
      const column = index % 3;
      const width = 184;
      const height = 232;
      const x = 22 + (column * 192);
      const yTop = 752 - (row * 240);
      content += boardCommands(record, startIndex + index + 1, x, yTop, width, height, tournaments, ddsByDeal);
    });
    return content;
  }

  function buildPdf(records, tournaments, ddsByDeal) {
    if (!records.length) throw new Error("Generate a training set first.");
    const pages = [];
    for (let index = 0; index < records.length; index += 9) pages.push(records.slice(index, index + 9));

    const objects = [];
    const pageIds = pages.map((_, index) => 5 + (index * 2));
    objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
    objects[2] = `<< /Type /Pages /Kids [${pageIds.map((id) => `${id} 0 R`).join(" ")}] /Count ${pages.length} >>`;
    objects[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";
    objects[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>";

    pages.forEach((pageRecords, index) => {
      const pageId = 5 + (index * 2);
      const contentId = pageId + 1;
      const content = pageContent(pageRecords, index * 9, tournaments, ddsByDeal);
      objects[pageId] = `<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ${contentId} 0 R >>`;
      objects[contentId] = `<< /Length ${content.length} >>\nstream\n${content}endstream`;
    });

    let pdf = "%PDF-1.4\n";
    const offsets = [0];
    for (let id = 1; id < objects.length; id += 1) {
      offsets[id] = pdf.length;
      pdf += `${id} 0 obj\n${objects[id]}\nendobj\n`;
    }
    const xrefOffset = pdf.length;
    pdf += `xref\n0 ${objects.length}\n0000000000 65535 f \n`;
    for (let id = 1; id < objects.length; id += 1) {
      pdf += `${String(offsets[id]).padStart(10, "0")} 00000 n \n`;
    }
    pdf += `trailer\n<< /Size ${objects.length} /Root 1 0 R >>\nstartxref\n${xrefOffset}\n%%EOF\n`;
    return new TextEncoder().encode(pdf);
  }

  return {
    parseBoard,
    randomSample,
    weeklySample,
    isoWeekKey,
    difficultyScore,
    assessDifficulty,
    profileAllocation,
    profileCapacity,
    weeklyProfileSample,
    randomProfileSample,
    difficultyProfiles,
    difficultyAssessmentVersion,
    buildLin,
    ddsPbn,
    buildPdf,
  };
}));
