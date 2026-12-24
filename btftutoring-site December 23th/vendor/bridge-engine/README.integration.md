# Table 2 bridge-engine integration

Upstream: https://github.com/kduffie/bridge-engine
Pinned revision: `aa942930747ab4fda008af492e8b6f61f6e08fd1`
Upstream package version: `0.2.0`
Author/copyright: Kingston Duffie, 2022. See the complete MIT license in `LICENSE`.

The upstream TypeScript source in `src/` is retained unchanged for attribution and comparison. The website runs its **BasicCardPlayer strategy adapted to PHP** in `minibridge-bridge-engine.php`; it does not run a Node service or the full upstream BridgeTable/bidding engine. MiniBridge's existing game, contract selection, scoring and shared table handling remain the website's own implementation.

The adapter accepts only the playing hand, the public current trick, trump and actual seat. It does not receive hidden hands or call an external robot service. Table 2 uses this adapter directly, so there is no additional cloud service or robot subscription.

Rules from upstream: select a suit randomly and lead its lowest card; play low in second hand; in third hand play high when necessary to beat an opponent, ruff or overruff where applicable; in fourth hand cover economically. Preserve partner's winning trick when possible and prefer discards outside trumps.

Integration corrections:

1. Restrict the hand passed to the policy to the legal follow-suit cards when applicable. The original fourth-hand implementation can suggest a trump or off-suit discard despite having cards in the led suit.
2. Use dummy's actual playing seat while playing from dummy, so partner identification is correct.
3. Use suit/rank strings directly rather than upstream `Card.parse`, which maps several honour ranks incorrectly in this revision.
4. Compare card ranks in bridge order (`2 ... A`) instead of the original `getLowestCard` lexical letter comparison (`A < K`).

The Node comparison test runs the actual upstream BasicCardPlayer, Card, CardSuit, CardSet and Trick source after stripping TypeScript annotations and adapting import/export bindings. It changes the one lexical rank comparison in CardSet to bridge rank order, then compares the PHP policy with that reference using the same legal-card and actual-seat corrections. The upstream BasicCardPlayer decision code itself is executed unchanged.

This is a practice level between the website's trivial Table 1 robot and the full-information DDS robots by design. It is not a measured expert-strength engine; children's practice should determine whether further rule adjustments are useful. BEN deployment files are retained separately for possible future use, but Table 2 does not call BEN by default.

Validation: 8,084 decisions matched the upstream strategy with the documented corrections, including 40 complete reference boards. The real PHP MiniBridge backend also completed 50 all-robot boards (13 tricks and 52 cards each) with legal play, dummy control and balanced scoring. No remote robot calls were used.
