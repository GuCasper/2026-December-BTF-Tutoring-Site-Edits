# Table 2 BEN service

This is a separate authenticated service for the PHP MiniBridge tables. It runs the actual [BEN engine](https://github.com/lorserker/ben) at revision `72653ec1b5c17116faea229e9b975ea5622aa1f7`, with an initial intermediate practice profile. It does not change the existing DDS Render service.

## Status

The user chose to retain the integration files and postpone paid deployment on 13 October 2026. Table 2 has since been switched to the free bridge-engine PHP adaptation. The BEN client, gateway, Docker source and Render Blueprint remain available, but are not called by Table 2. Reactivating BEN requires explicitly changing Table 2's engine routing in `minibridge-room-api.php` as well as deploying/configuring the service. Local BEN tests use a mock API and validate the pinned upstream configuration/sampler patch. They do **not** establish that the complete BEN image builds, that the TensorFlow engine starts, or that the desired difficulty has been achieved. No BEN cloud service has been created.

## Difficulty and information

- Table 1 retains its basic robot.
- Table 2 requests BEN moves. BEN receives the controller's original 13 cards, the original dummy after the opening lead, and the public chronological play history. It does not receive either hidden opponent hand.
- The profile uses 12 play samples instead of the upstream default 200. PIMC, ACE and SuitC are disabled; the opening lead uses the neural-network recommendation. This is a starting configuration to be calibrated with children, not a guaranteed ranking of playing strength.
- BEN still uses DDS internally to evaluate **sampled unknown deals**, which differs from the existing DDS robots solving the actual four hands.
- The remote service is only used for card play. MiniBridge's HCP-based declarer selection and contract UI remain unchanged.
- If BEN is unavailable or returns an illegal move, Table 2 uses a local intermediate backup. It follows suit, can take a trick with the cheapest current winner, preserves partner's winning trick, and avoids unnecessary trump discards. It makes no search over actual hidden hands.
- After a failed remote request, the table waits 30 seconds before retrying, preventing a timeout on every subsequent card. The room and lobby distinguish an active BEN response from the backup.

## MiniBridge adaptation

BEN's REST API requires an auction context and two original 13-card hands during play. The adapter encodes only the actual dealer, chosen contract and declarer as a minimal structural context. It does not invent a partnership bidding system or perform a real auction.

`prepare.py` disables bidding-information HCP/shape inference and bid-probability weighting. It adds a guarded early return to the pinned upstream `Sample.get_bid_scores` so the structural context is not used as evidence about hidden hands. The lead neural network still uses the minimal contract context, so this is an approximate adaptation to MiniBridge that needs real-play calibration.

During dummy's turn, the API is called as declarer, using declarer's original hand and public dummy. BEN replays all previously played cards against those original hands. The gateway independently reconstructs the turn and legal cards and validates the recommendation again. A remaining 12-card hand is never passed as an original 13-card hand.

References: [BEN API](https://github.com/lorserker/ben/blob/main/README-api.md), [website integration](https://github.com/lorserker/ben/blob/main/WEBSITE-INTEGRATION.md), [strength/speed settings](https://github.com/lorserker/ben/blob/main/README-speed.MD).

## Deploy on Render

Publish the **contents of this directory** to a dedicated repository or branch, then use its `Dockerfile` with build context `.`. The included `render.yaml` assumes this directory is the repository root.

Proposed deployment:

- Workspace: My Workspace (`tea-dau34ro93c1s73chpm0g`), confirmed by the user.
- Service: `btf-minibridge-ben`, separate from `btf-minibridge-dds`.
- Region: Ohio, matching the DDS service.
- Runtime: Docker; Dockerfile `./Dockerfile`; context `.`.
- Initial compute proposal: `1c-2g` (1 CPU, 2 GB RAM), US$25/month at the checked [Render pricing](https://render.com/pricing). This paid instance has not been authorized or created. RAM adequacy is an estimate until the live engine is measured. Do not upgrade to a larger paid plan without approval.
- Set a new random `BEN_API_TOKEN` with at least 24 characters; keep it separate from the DDS token.
- Public listener: `PORT=10000`. BEN itself binds only `127.0.0.1:8085`.
- Optional readiness path: `/health`, which returns 200 only when BEN's model-backed API responds.
- Disable automatic deployment until the initial build and live checks pass.

The Docker build fetches the pinned upstream source, installs its Python 3.12 dependencies, derives the profile and verifies that the upstream DDS extension imports. A build failure at this step is a real deployment blocker to fix, not evidence of a running BEN service.

## Connect the PHP website

After `/health` and the live smoke test pass:

1. Upload `minibridge-ben.php`, the updated `minibridge-room-api.php`, and the updated `mini-bridge-robots.html` to the existing PHP site.
2. Copy `minibridge-ben-config.php.example` to `minibridge-ben-config.php` **only on the PHP host**. Set `url` to `https://<actual-service>.onrender.com/solve` and `token` to the Render BEN token.
3. Alternatively set `MINIBRIDGE_BEN_URL` and `MINIBRIDGE_BEN_TOKEN` in the PHP server environment.
4. Verify Table 2 displays `BEN · intermediate profile` after an actual BEN move. A pending/backup label is not proof of successful integration.

The populated config and tokens must never be committed, bundled with public source, or exposed in browser responses. The source package excludes existing private configuration and all player/chat data.

## Verification

From the website root:

```text
php tests/minibridge-ben.test.php
python tests/ben-service.test.py
node tests/site-seo.test.mjs --static
```

On a machine with the token held in the environment, run:

```text
python ben-service/smoke.py https://<actual-service>.onrender.com --full
```

This exercises all 52 actual BEN card recommendations, including the opening lead, dummy control, both defenders and replay after each trick. It prints only validation counts and response times, never cards or credentials.

Then measure memory, latency and actual play quality before changing the profile. Fewer samples limit search effort but do not mathematically guarantee BEN loses more often than DDS on every board.

## Attribution and source

BEN is distributed by its authors under GPL-3.0. The image retains upstream source and its `LICENSE`. The exact revision, configuration changes and sampler modification are provided in this deployment source; `prepare.py` is the reproducible modification script. The authenticated gateway and PHP adapter are project-specific integration code. No BBO robot service has been connected, and BEN's upstream model labels are not a claim that this service uses BBO's proprietary GIB service.
