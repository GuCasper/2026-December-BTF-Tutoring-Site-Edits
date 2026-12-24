# Suit combination practice

Local implementation in `bridge-converter.html`, below Customize Your Championship Boards.

## Delivered

- 56 distinct replacement source photos indexed; original superseded batch excluded.
- Raw OCR preserved in the protected minibridge-data directory. OCR loses holdings and table alignment and is NOT an answer key.
- 517 manually transcribed trick-target questions, original wording shortened, with holdings, book entry identifiers, printed rounded success percentages, and selected defensive qualifications.
- JSON and SQLite databases in `minibridge-data/suit-combinations/` (existing Apache deny rule applies).
- Browser dataset contains only quiz content, not raw OCR or Library identifiers.
- Topic filters, shuffled questions and choices, answer feedback, recommended-line probability, retry, next, and first-attempt session scoring. Mobile stacking and keyboard controls.

## Material limitations

This is a partial transcription, not a complete database of all chapter information. Missing entries, Max/average-trick rows, alternate lines and defensive footnotes still require systematic visual transcription and independent editorial review. The chapter introduction was not supplied; exercise assumptions are explicitly described in the interface. No exact-probability solver is implemented. Printed probabilities are not independently recalculated. Distractors are deliberately basic to avoid asserting that an equivalent line is wrong; advanced instructional distractors need authoring and review.

No production deployment has been performed. No hosting credentials or repository identity were available in this checkout. Upload the HTML, CSS and two browser JS files together to the existing hosting service when ready. Never expose the protected database directory or scripts as public downloadable assets.

## Rebuild and test

From project root:

```
node scripts/build-suit-combinations.mjs
node tests/suit-combination-quiz.test.mjs
```

Tests cover rank validity, unique IDs, target bounds, JSON/SQLite count parity, answer locking, probability feedback, retry score protection, topic changes, next-question behavior and mobile overflow. They do not establish bridge-theory correctness of all transcribed entries. Source photos remain authoritative.
