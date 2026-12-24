(function () {
  const seats = ["N", "E", "S", "W"];
  const linSeatOrder = ["S", "W", "N", "E"];
  const suits = ["S", "H", "D", "C"];
  const allCards = [];
  suits.forEach((suit) => "AKQJT98765432".split("").forEach((rank) => allCards.push(suit + rank)));

  const state = {
    direction: "lin-to-pbn",
    lastBoardCount: 1,
    lastDate: todayIsoDate(),
  };

  const input = document.getElementById("bridge-input");
  const output = document.getElementById("bridge-output");
  const status = document.getElementById("converter-status");
  const inputLabel = document.getElementById("input-label");
  const outputLabel = document.getElementById("output-label");
  const fileInput = document.getElementById("file-upload");
  const progressFill = document.getElementById("progress-fill");
  const progressLabel = document.getElementById("progress-label");
  const maxUploadBytes = 2 * 1024 * 1024;

  const sampleLin = "pn|South,West,North,East|st||md|3SAQJ.HK32.DT98.CA742,SKT9.HQJT9.DKQ2.CKJ3,S8765.HA876.DA3.CQ98,S432.H54.DJ7654.CT65|sv|n|ah|Board 7|mb|1N|mb|p|mb|3N|mb|p|mb|p|mb|p|pc|D5|pc|D8|pc|DQ|pc|DA|pg||";
  const samplePbn = `[Event "Bridge the Future sample"]
[Site "Barrie, ON"]
[Date "2026.08.18"]
[Board "7"]
[West "West"]
[North "North"]
[East "East"]
[South "South"]
[Dealer "N"]
[Vulnerable "NS"]
[Deal "N:8765.A876.A3.Q98 432.54.J7654.T65 AQJ.K32.T98.A742 KT9.QJT9.KQ2.KJ3"]
[Auction "N"]
1NT Pass 3NT Pass
Pass Pass
[Play "E"]
D5 D8 DQ DA`;

  function setStatus(message, isError) {
    status.textContent = message;
    status.classList.toggle("error", Boolean(isError));
  }

  function setProgress(percent, label) {
    const value = Math.max(0, Math.min(100, Math.round(percent)));
    progressFill.style.width = value + "%";
    progressLabel.textContent = label ? `${value}% · ${label}` : `${value}%`;
  }

  function sleep(ms) {
    return new Promise((resolve) => window.setTimeout(resolve, ms));
  }

  function todayIsoDate() {
    const now = new Date();
    const year = now.getFullYear();
    const month = String(now.getMonth() + 1).padStart(2, "0");
    const day = String(now.getDate()).padStart(2, "0");
    return `${year}-${month}-${day}`;
  }

  function normalizeIsoDate(value) {
    const text = String(value || "").trim();
    const match = text.match(/^(\d{4})[-./](\d{1,2})[-./](\d{1,2})$/);
    if (!match) return todayIsoDate();
    return `${match[1]}-${match[2].padStart(2, "0")}-${match[3].padStart(2, "0")}`;
  }

  function pbnDateValue(board) {
    return normalizeIsoDate(board.tags.Date).replace(/-/g, ".");
  }

  function compactDate(value) {
    return normalizeIsoDate(value).replace(/-/g, "");
  }

  function tournamentEventTitle(board) {
    return `Bridge Tournament on ${normalizeIsoDate(board.tags.Date)}`;
  }

  function nextSeat(seat) {
    return seats[(seats.indexOf(seat) + 1) % 4];
  }

  function normalizeRanks(value) {
    return (value || "")
      .toUpperCase()
      .replace(/10/g, "T")
      .replace(/[^AKQJT98765432-]/g, "")
      .replace(/-/g, "");
  }

  function emptyHands() {
    return {
      N: { S: "", H: "", D: "", C: "" },
      E: { S: "", H: "", D: "", C: "" },
      S: { S: "", H: "", D: "", C: "" },
      W: { S: "", H: "", D: "", C: "" },
    };
  }

  function parseLinHand(value) {
    const hand = { S: "", H: "", D: "", C: "" };
    let currentSuit = null;
    const text = (value || "").toUpperCase().replace(/10/g, "T");
    for (const char of text) {
      if (suits.includes(char)) {
        currentSuit = char;
      } else if (currentSuit && "AKQJT98765432".includes(char)) {
        hand[currentSuit] += char;
      }
    }
    return hand;
  }

  function handToLin(hand) {
    return suits.map((suit) => suit + normalizeRanks(hand[suit])).join("");
  }

  function parsePbnHand(value) {
    const parts = (value || "").split(".");
    return {
      S: normalizeRanks(parts[0] || ""),
      H: normalizeRanks(parts[1] || ""),
      D: normalizeRanks(parts[2] || ""),
      C: normalizeRanks(parts[3] || ""),
    };
  }

  function handToPbn(hand) {
    return suits.map((suit) => normalizeRanks(hand[suit]) || "-").join(".").replace(/-/g, "");
  }

  function cardsInHand(hand) {
    const cards = [];
    suits.forEach((suit) => normalizeRanks(hand[suit]).split("").forEach((rank) => cards.push(suit + rank)));
    return cards;
  }

  function fillMissingHand(hands) {
    const used = new Set();
    Object.values(hands).forEach((hand) => cardsInHand(hand).forEach((card) => used.add(card)));
    const missing = allCards.filter((card) => !used.has(card));
    if (missing.length !== 13) return;
    const emptySeat = seats.find((seat) => cardsInHand(hands[seat]).length === 0);
    if (!emptySeat) return;
    suits.forEach((suit) => {
      hands[emptySeat][suit] = missing.filter((card) => card[0] === suit).map((card) => card[1]).join("");
    });
  }

  function parseLinTokens(text) {
    const raw = text.replace(/\r/g, "").trim();
    const parts = raw.split("|");
    const tokens = [];
    for (let index = 0; index < parts.length - 1; index += 2) {
      const key = parts[index].trim().toLowerCase();
      const value = parts[index + 1] || "";
      if (key) tokens.push({ key, value });
    }
    return tokens;
  }

  function splitLinRecords(text) {
    const raw = text.replace(/\r/g, "").trim();
    if (!raw) return [];
    const tokens = parseLinTokens(raw);
    if (tokens.filter(({ key }) => key === "qx").length <= 1) return [raw];

    const records = [];
    let activeNames = null;
    let current = null;

    tokens.forEach((token) => {
      if (token.key === "pn") {
        activeNames = token;
        return;
      }
      if (token.key === "qx") {
        if (current) records.push(current);
        current = activeNames ? [activeNames, token] : [token];
        return;
      }
      if (current) current.push(token);
    });

    if (current) records.push(current);
    return records.map((record) => record.map(({ key, value }) => `${key}|${value}|`).join(""));
  }

  function splitPbnRecords(text) {
    const raw = text.replace(/\r/g, "").trim();
    if (!raw) return [];
    const starts = [];
    const recordPattern = /(^|\n)\s*\[(Event|Board)\s+"/gim;
    let match;
    while ((match = recordPattern.exec(raw))) {
      starts.push(match.index + match[1].length);
    }
    const records = starts.length > 1
      ? starts.map((start, index) => raw.slice(start, starts[index + 1] || raw.length).trim()).filter((record) => /\[Deal\s+"/i.test(record))
      : [raw];
    return records.filter(Boolean);
  }

  function parseLin(text) {
    const tokens = parseLinTokens(text);
    const board = {
      tags: {},
      names: { N: "North", E: "East", S: "South", W: "West" },
      hands: emptyHands(),
      dealer: "N",
      vulnerable: "None",
      auction: [],
      play: [],
    };

    tokens.forEach(({ key, value }) => {
      if (key === "pn") {
        const names = value.split(",").map((name) => name.trim()).filter(Boolean);
        linSeatOrder.forEach((seat, index) => {
          if (names[index]) board.names[seat] = names[index];
        });
      }
      if (key === "ah") {
        const match = value.match(/board\s*(\d+)/i) || value.match(/\b(\d+)\b/);
        if (match) board.tags.Board = match[1];
      }
      if (key === "dt") {
        board.tags.Date = normalizeIsoDate(value).replace(/-/g, ".");
      }
      if (key === "vg") {
        board.tags.Event = value.trim();
      }
      if (key === "md") {
        const dealerCode = value.trim()[0];
        board.dealer = { 1: "S", 2: "W", 3: "N", 4: "E" }[dealerCode] || "N";
        const handParts = value.trim().slice(1).split(",");
        linSeatOrder.forEach((seat, index) => {
          if (handParts[index]) board.hands[seat] = parseLinHand(handParts[index]);
        });
        fillMissingHand(board.hands);
      }
      if (key === "sv") {
        board.vulnerable = { n: "NS", e: "EW", b: "All", o: "None", "0": "None", "-": "None" }[value.trim().toLowerCase()] || "None";
      }
      if (key === "mb") {
        board.auction.push(linBidToPbn(value));
      }
      if (key === "pc") {
        const card = normalizeCard(value);
        if (card) board.play.push(card);
      }
    });

    return board;
  }

  function parseLinRecords(text) {
    return splitLinRecords(text).map(parseLin);
  }

  function parsePbn(text) {
    const tags = {};
    const tagRegex = /^\[(\w+)\s+"([^"]*)"\]\s*$/gm;
    let match;
    while ((match = tagRegex.exec(text))) tags[match[1]] = match[2];

    const board = {
      tags,
      names: {
        N: tags.North || "North",
        E: tags.East || "East",
        S: tags.South || "South",
        W: tags.West || "West",
      },
      hands: emptyHands(),
      dealer: (tags.Dealer || "N").toUpperCase()[0] || "N",
      vulnerable: normalizeVul(tags.Vulnerable || "None"),
      auction: expandAuctionTokens(parsePbnSection(text, "Auction")),
      play: parsePbnSection(text, "Play").map(normalizeCard).filter(Boolean),
    };

    if (tags.Deal) {
      const dealMatch = tags.Deal.match(/^([NESW]):(.+)$/i);
      if (dealMatch) {
        const firstSeat = dealMatch[1].toUpperCase();
        const handParts = dealMatch[2].trim().split(/\s+/);
        let seat = firstSeat;
        handParts.slice(0, 4).forEach((handText) => {
          board.hands[seat] = parsePbnHand(handText);
          seat = nextSeat(seat);
        });
      }
    }
    return board;
  }

  function parsePbnRecords(text) {
    return splitPbnRecords(text).map(parsePbn);
  }

  function parsePbnSection(text, sectionName) {
    const header = new RegExp(`^\\[${sectionName}\\s+"([^"]*)"\\]\\s*$`, "im");
    const match = header.exec(text);
    if (!match) return [];
    const start = match.index + match[0].length;
    const rest = text.slice(start);
    const endMatch = /^\[\w+\s+"/m.exec(rest);
    const section = (endMatch ? rest.slice(0, endMatch.index) : rest)
      .replace(/\{[^}]*\}/g, " ")
      .replace(/;.*/g, " ")
      .replace(/\$/g, " ");
    return section.split(/\s+/).map((token) => token.trim()).filter(Boolean).filter((token) => !/^\d+\.*$/.test(token));
  }

  function expandAuctionTokens(tokens) {
    const calls = [];
    tokens.forEach((token) => {
      if (token.toUpperCase() === "AP") {
        const neededPasses = calls.length === 0 ? 4 : 3;
        for (let index = 0; index < neededPasses; index += 1) calls.push("Pass");
      } else {
        calls.push(pbnBidClean(token));
      }
    });
    return calls;
  }

  function normalizeVul(value) {
    const vul = (value || "").trim().toUpperCase();
    if (["N-S", "NS"].includes(vul)) return "NS";
    if (["E-W", "EW"].includes(vul)) return "EW";
    if (["ALL", "BOTH"].includes(vul)) return "All";
    return "None";
  }

  function linVulCode(value) {
    return { NS: "n", EW: "e", All: "b", None: "0" }[normalizeVul(value)] || "0";
  }

  function linBidToPbn(value) {
    const bid = (value || "").trim().toUpperCase();
    if (!bid || bid === "-") return "Pass";
    if (bid === "P" || bid === "PASS") return "Pass";
    if (bid === "D" || bid === "X" || bid === "DBL") return "X";
    if (bid === "R" || bid === "XX" || bid === "RDBL") return "XX";
    return bid.replace(/N$/, "NT");
  }

  function pbnBidToLin(value) {
    const bid = pbnBidClean(value).toUpperCase();
    if (bid === "PASS" || bid === "P") return "p";
    if (bid === "X" || bid === "DBL") return "d";
    if (bid === "XX" || bid === "RDBL") return "r";
    return bid.replace("NT", "N").toLowerCase();
  }

  function pbnBidClean(value) {
    const bid = (value || "").trim().replace(/[!?]+/g, "");
    if (/^pass$/i.test(bid)) return "Pass";
    if (/^double$/i.test(bid)) return "X";
    if (/^redouble$/i.test(bid)) return "XX";
    return bid.toUpperCase().replace(/N$/, "NT");
  }

  function normalizeCard(value) {
    const card = (value || "").trim().toUpperCase().replace(/10/g, "T");
    const match = card.match(/^([SHDC])([AKQJT98765432])$/) || card.match(/^([AKQJT98765432])([SHDC])$/);
    if (!match) return "";
    return suits.includes(match[1]) ? match[1] + match[2] : match[2] + match[1];
  }

  function validateFile(file) {
    if (!file) throw new Error("Choose a LIN, PBN, or text file first.");
    if (file.size === 0) throw new Error("This file is empty.");
    if (file.size > maxUploadBytes) throw new Error("Please upload a file smaller than 2 MB.");
    const name = file.name.toLowerCase();
    if (!/\.(lin|pbn|txt)$/.test(name)) throw new Error("Please upload a .lin, .pbn, or .txt file.");
  }

  function validateSourceText(text, direction) {
    if (!text || text.trim().length < 8) throw new Error("Paste or upload a hand record first.");
    if (direction === "lin-to-pbn") {
      if (!/(^|\|)md\|/i.test(text)) throw new Error("This does not look like a BBO LIN file. Missing md| deal data.");
      if (!/(^|\|)(mb|pc|ah|pn|sv)\|/i.test(text)) throw new Error("This LIN file is missing recognizable bridge fields.");
    } else {
      if (!/\[Deal\s+"/i.test(text)) throw new Error("This does not look like a PBN file. Missing [Deal] tag.");
      if (!/\[(Dealer|Vulnerable|Board)\s+"/i.test(text)) throw new Error("This PBN file is missing common board tags.");
    }
  }

  function validateBoard(board, boardIndex) {
    const label = board.tags.Board ? `Board ${board.tags.Board}` : `record ${boardIndex + 1}`;
    const errors = [];
    if (!seats.includes(board.dealer)) errors.push("Dealer must be N, E, S, or W.");

    const seen = new Map();
    seats.forEach((seat) => {
      const cards = cardsInHand(board.hands[seat]);
      if (cards.length !== 13) errors.push(`${seat} has ${cards.length} cards instead of 13.`);
      cards.forEach((card) => {
        if (seen.has(card)) errors.push(`${card} appears in both ${seen.get(card)} and ${seat}.`);
        seen.set(card, seat);
      });
    });
    if (seen.size !== 52) errors.push(`The deal has ${seen.size} unique cards instead of 52.`);

    const badBids = board.auction.filter((bid) => !/^(Pass|X|XX|[1-7](C|D|H|S|NT))$/i.test(pbnBidClean(bid)));
    if (badBids.length) errors.push(`Unrecognized auction call: ${badBids[0]}.`);

    const badPlay = board.play.filter((card) => !/^([SHDC][AKQJT98765432])$/.test(normalizeCard(card)));
    if (badPlay.length) errors.push(`Unrecognized play card: ${badPlay[0]}.`);

    const played = new Set();
    board.play.forEach((card) => {
      const normalized = normalizeCard(card);
      if (played.has(normalized)) errors.push(`${normalized} is played more than once.`);
      played.add(normalized);
      if (!seen.has(normalized)) errors.push(`${normalized} is not in the deal.`);
    });

    if (errors.length) throw new Error(`${label}: ${errors.slice(0, 3).join(" ")}`);
  }

  function validateBoards(boards) {
    if (!boards.length) throw new Error("No complete bridge records were found.");
    boards.forEach((board, index) => validateBoard(board, index));
  }

  function orderedDeal(hands, startSeat) {
    const ordered = [];
    let seat = startSeat;
    for (let index = 0; index < 4; index += 1) {
      ordered.push(handToPbn(hands[seat]));
      seat = nextSeat(seat);
    }
    return `${startSeat}:${ordered.join(" ")}`;
  }

  function formatAuction(calls) {
    if (!calls.length) return "";
    const lines = [];
    for (let index = 0; index < calls.length; index += 4) {
      lines.push(calls.slice(index, index + 4).join(" "));
    }
    return lines.join("\n");
  }

  function formatPlay(cards) {
    if (!cards.length) return "";
    const lines = [];
    for (let index = 0; index < cards.length; index += 4) {
      lines.push(cards.slice(index, index + 4).join(" "));
    }
    return lines.join("\n");
  }

  function openingLeader(board) {
    const calls = board.auction || [];
    const dealer = board.dealer || "N";
    let seat = dealer;
    let finalContract = null;
    const strainBidders = {};
    calls.forEach((call) => {
      const cleaned = pbnBidClean(call).toUpperCase();
      const contract = cleaned.match(/^([1-7])(C|D|H|S|NT)$/);
      if (contract) {
        finalContract = { seat, strain: contract[2] };
        strainBidders[seat + contract[2]] = true;
      }
      if (["PASS", "P", "X", "XX"].includes(cleaned) || contract) seat = nextSeat(seat);
    });
    if (!finalContract) return dealer;
    const declaringSide = ["N", "S"].includes(finalContract.seat) ? ["N", "S"] : ["E", "W"];
    seat = dealer;
    for (const call of calls) {
      const cleaned = pbnBidClean(call).toUpperCase();
      const contract = cleaned.match(/^([1-7])(C|D|H|S|NT)$/);
      if (contract && contract[2] === finalContract.strain && declaringSide.includes(seat)) {
        return nextSeat(seat);
      }
      if (["PASS", "P", "X", "XX"].includes(cleaned) || contract) seat = nextSeat(seat);
    }
    return nextSeat(finalContract.seat);
  }

  function boardToPbn(board) {
    const tags = {
      Event: tournamentEventTitle(board),
      Site: board.tags.Site || "Bridge the Future Tutoring",
      Date: pbnDateValue(board),
      Board: board.tags.Board || "1",
      West: board.names.W || "West",
      North: board.names.N || "North",
      East: board.names.E || "East",
      South: board.names.S || "South",
      Dealer: board.dealer || "N",
      Vulnerable: normalizeVul(board.vulnerable),
      Deal: orderedDeal(board.hands, board.dealer || "N"),
    };
    const lines = Object.entries(tags).map(([key, value]) => `[${key} "${value}"]`);
    if (board.auction.length) {
      lines.push(`[Auction "${board.dealer || "N"}"]`, formatAuction(board.auction));
    }
    if (board.play.length) {
      lines.push(`[Play "${openingLeader(board)}"]`, formatPlay(board.play));
    }
    return lines.join("\n") + "\n";
  }

  function boardToLin(board) {
    const dealerCode = { S: "1", W: "2", N: "3", E: "4" }[board.dealer || "N"] || "3";
    const deal = dealerCode + linSeatOrder.slice(0, 3).map((seat) => handToLin(board.hands[seat])).join(",");
    const boardNumber = board.tags.Board || "1";
    const parts = [
      "qx", `o${boardNumber}`,
      "md", deal,
      "rh", "",
      "ah", `Board ${boardNumber}`,
      "sv", linVulCode(board.vulnerable),
    ];
    parts.push("pg", "");
    return parts.join("|") + "|";
  }

  function detectDirection(text) {
    if (/^\s*\[/m.test(text) || /\[Deal\s+"/i.test(text)) return "pbn-to-lin";
    if (/(^|\|)md\|/i.test(text) || /(^|\|)mb\|/i.test(text)) return "lin-to-pbn";
    return state.direction;
  }

  function updateLabels() {
    const isLinToPbn = state.direction === "lin-to-pbn";
    inputLabel.textContent = isLinToPbn ? "BBO LIN input" : "PBN input";
    outputLabel.textContent = isLinToPbn ? "PBN output" : "BBO LIN output";
    input.placeholder = isLinToPbn ? "Paste a BBO LIN record here" : "Paste a PBN record here";
    output.placeholder = isLinToPbn ? "Converted PBN will appear here" : "Converted LIN will appear here";
    document.querySelectorAll(".tool-tab").forEach((button) => {
      button.classList.toggle("active", button.dataset.direction === state.direction);
    });
  }

  function runConversion() {
    const text = input.value.trim();
    validateSourceText(text, state.direction);
    const boards = state.direction === "lin-to-pbn" ? parseLinRecords(text) : parsePbnRecords(text);
    validateBoards(boards);
    const converted = state.direction === "lin-to-pbn"
      ? boards.map(boardToPbn).join("\n")
      : boards.map(boardToLin).join("\n") + "\n";
    state.lastBoardCount = boards.length;
    state.lastDate = normalizeIsoDate(boards[0].tags.Date);
    output.value = converted;
    setStatus(boards.length === 1 ? "Converted." : `Converted ${boards.length} boards.`);
    return { boards, converted };
  }

  async function convert(options) {
    const settings = options || {};
    try {
      setStatus("Converting...");
      setProgress(8, settings.fileName ? "File loaded" : "Ready");
      await sleep(90);
      setProgress(32, "Validating");
      await sleep(90);
      const result = runConversion();
      setProgress(74, "Converting");
      await sleep(120);
      setProgress(100, "Done");
      if (settings.download) downloadConverted(settings.fileName);
      return result;
    } catch (error) {
      output.value = "";
      setProgress(0, "Stopped");
      setStatus(error.message || "Could not convert this record.", true);
      return null;
    }
  }

  document.querySelectorAll(".tool-tab").forEach((button) => {
    button.addEventListener("click", () => {
      state.direction = button.dataset.direction;
      updateLabels();
      output.value = "";
      setProgress(0);
      setStatus("");
    });
  });

  function outputFileName() {
    const extension = state.direction === "lin-to-pbn" ? "pbn" : "lin";
    const boardCount = Math.max(1, Number(state.lastBoardCount) || 1);
    return `Bridge Hand Records ${compactDate(state.lastDate)} ${boardCount}bds.${extension}`;
  }

  function downloadConverted() {
    if (!output.value) return setStatus("Nothing to download.", true);
    const blob = new Blob([output.value], { type: "text/plain;charset=utf-8" });
    const link = document.createElement("a");
    link.href = URL.createObjectURL(blob);
    link.download = outputFileName();
    link.click();
    URL.revokeObjectURL(link.href);
    setStatus(`Converted and downloaded ${link.download}.`);
  }

  function readFileAsText(file) {
    return new Promise((resolve, reject) => {
      const reader = new FileReader();
      reader.onprogress = (event) => {
        if (event.lengthComputable) {
          setProgress(Math.min(28, (event.loaded / event.total) * 28), "Reading");
        }
      };
      reader.onerror = () => reject(new Error("Could not read this file."));
      reader.onload = () => resolve(String(reader.result || ""));
      reader.readAsText(file);
    });
  }

  document.getElementById("upload-file").addEventListener("click", () => {
    fileInput.click();
  });

  fileInput.addEventListener("change", async () => {
    const file = fileInput.files && fileInput.files[0];
    try {
      validateFile(file);
      setProgress(2, "Reading");
      const text = await readFileAsText(file);
      input.value = text;
      state.direction = detectDirection(text);
      updateLabels();
      setProgress(30, "Loaded");
      setStatus(`Loaded ${file.name}.`);
      await convert({ download: true, fileName: file.name });
    } catch (error) {
      output.value = "";
      setProgress(0, "Stopped");
      setStatus(error.message || "Could not upload this file.", true);
    } finally {
      fileInput.value = "";
    }
  });

  document.getElementById("convert-button").addEventListener("click", convert);
  document.getElementById("detect-format").addEventListener("click", () => {
    state.direction = detectDirection(input.value);
    updateLabels();
    convert();
  });
  document.getElementById("load-sample").addEventListener("click", () => {
    input.value = state.direction === "lin-to-pbn" ? sampleLin : samplePbn;
    convert();
  });
  document.getElementById("clear-converter").addEventListener("click", () => {
    input.value = "";
    output.value = "";
    state.lastBoardCount = 1;
    state.lastDate = todayIsoDate();
    setProgress(0);
    setStatus("");
  });
  document.getElementById("copy-output").addEventListener("click", async () => {
    if (!output.value) return setStatus("Nothing to copy.", true);
    try {
      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(output.value);
      } else {
        output.focus();
        output.select();
        document.execCommand("copy");
      }
      setStatus("Copied.");
    } catch (error) {
      output.focus();
      output.select();
      setStatus("Select the output and copy it manually.", true);
    }
  });
  document.getElementById("download-output").addEventListener("click", () => {
    downloadConverted();
  });
  input.addEventListener("input", () => {
    if (input.value.trim().length > 12) {
      state.direction = detectDirection(input.value);
      updateLabels();
      convert();
    }
  });

  updateLabels();
  setProgress(0);
})();
