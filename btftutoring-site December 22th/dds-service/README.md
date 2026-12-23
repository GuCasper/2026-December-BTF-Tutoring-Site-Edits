# MiniBridge DDS service

This small private HTTP service runs the bundled Double Dummy Solver (DDS). The GoDaddy PHP room server calls `/solve` when a robot must play a card. If the service is unavailable or times out, the game automatically uses the basic local robot. The MiniBridge browser separately runs the bundled DDS worker after a board finishes, using the original hands to display the four-seat trick table and optimal par contracts without requiring a service update.

## Deploy

Build from the website project root so Docker can copy `dds-service`, `vendor/bridge-dds`, and the shared `minibridge-dds-analysis.mjs` module:

```sh
docker build -f dds-service/Dockerfile -t btf-minibridge-dds .
docker run -d --restart unless-stopped -p 8080:8080 \
  -e DDS_API_TOKEN="use-a-long-random-secret" \
  --name btf-minibridge-dds btf-minibridge-dds
```

Put the service behind HTTPS (for example with a cloud container platform or reverse proxy). The public checks are:

```text
GET  /health
POST /solve
POST /analyze
```

## Connect GoDaddy

Copy `minibridge-config.php.example` to `minibridge-config.php` and fill in the HTTPS `/solve` URL and the same token. Upload the private config beside `minibridge-room-api.php`.

The default PHP timeout is 1.4 seconds. A DDS error, invalid answer, network failure, or timeout falls back to the existing basic robot. The token is sent server-to-server and is never included in the browser response.

## Complete-deal analysis

Authenticated `POST /analyze` and `POST /solve` with `"action":"analyze"` both run the shared analysis module. Send all four original hands, each containing 13 distinct card strings such as `"SA"`, `"HT"`, and `"C2"`:

```json
{
  "action": "analyze",
  "hands": {
    "north": ["SA", "SK", "SQ", "SJ", "ST", "S9", "S8", "S7", "S6", "S5", "S4", "S3", "S2"],
    "east": ["HA", "HK", "HQ", "HJ", "HT", "H9", "H8", "H7", "H6", "H5", "H4", "H3", "H2"],
    "south": ["DA", "DK", "DQ", "DJ", "DT", "D9", "D8", "D7", "D6", "D5", "D4", "D3", "D2"],
    "west": ["CA", "CK", "CQ", "CJ", "CT", "C9", "C8", "C7", "C6", "C5", "C4", "C3", "C2"]
  },
  "board": 1,
  "vulnerability": "none"
}
```

Requests require all 52 cards. `board` determines the dealer and standard vulnerability when not supplied explicitly. Vulnerability values are `none`, `NS`, `EW`, and `both`. The JSON response contains `analysis.engine`, `analysis.tricks[seat][strain]` for seats `north/east/south/west` and strains `C/D/H/S/NT`, and `analysis.par` with `score_ns`, `score_ew`, `contracts`, `dealer`, and `vulnerability`. Par scores use duplicate-bridge scoring and describe optimal contracts with both sides knowing all cards.

The browser worker uses the same module directly and needs no API token. Publish `minibridge-dds-worker.mjs`, `minibridge-dds-analysis.mjs`, and the bundled `vendor/bridge-dds` directory with the website, and serve `.mjs` as JavaScript and `.wasm` as `application/wasm`.

## Local run

Node.js 20 or newer is sufficient; there are no npm dependencies:

```sh
set DDS_API_TOKEN=use-a-long-random-secret
node dds-service/server.js
```

The bundled DDS wrapper is distributed under the Apache-2.0 license; see `vendor/bridge-dds/LICENSE`.
