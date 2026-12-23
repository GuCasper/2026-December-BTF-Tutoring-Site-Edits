import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {readFile, readdir, access, mkdir} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';
import path from 'node:path';
import {createRequire} from 'node:module';

const root = path.resolve(fileURLToPath(new URL('..', import.meta.url)));
const site = 'https://btftutoring.ca';
const files = (await readdir(root)).filter(file => file.endsWith('.html')).sort();
const problems = [];
const check = (condition, message) => { if (!condition) problems.push(message); };
function attributes(tag) {
  const values = {};
  for (const match of tag.matchAll(/([\w:.-]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+)))?/g)) {
    values[match[1].toLowerCase()] = match[2] ?? match[3] ?? match[4] ?? '';
  }
  return values;
}
const decode = value => value.replace(/&amp;/g, '&').replace(/&quot;/g, '"').replace(/&#39;/g, "'").trim();
const rows = [], titles = new Set(), descriptions = new Set(), indexableUrls = [];
for (const filename of files) {
  const html = await readFile(path.join(root, filename), 'utf8');
  const head = html.match(/<head\b[^>]*>([\s\S]*?)<\/head>/i)?.[1] || '';
  const metas = [...head.matchAll(/<meta\b[^>]*>/gi)].map(match => attributes(match[0]));
  const links = [...head.matchAll(/<link\b[^>]*>/gi)].map(match => attributes(match[0]));
  const meta = (key, kind = 'name') => metas.filter(item => item[kind]?.toLowerCase() === key).map(item => decode(item.content || ''));
  const requireMeta = (key, kind = 'name') => {
    const values = meta(key, kind);
    check(values.length === 1 && Boolean(values[0]), `${filename}: exactly one nonempty ${key}`);
    return values[0] || '';
  };
  const pageTitles = [...head.matchAll(/<title\b[^>]*>([\s\S]*?)<\/title>/gi)].map(match => decode(match[1]));
  check(pageTitles.length === 1 && Boolean(pageTitles[0]), `${filename}: exactly one nonempty title`);
  const title = pageTitles[0] || '';
  check(!titles.has(title.toLowerCase()), `${filename}: unique title`); titles.add(title.toLowerCase());
  const description = requireMeta('description');
  check(!descriptions.has(description.toLowerCase()), `${filename}: unique description`); descriptions.add(description.toLowerCase());
  const canonical = links.filter(link => link.rel === 'canonical').map(link => link.href);
  const expectedUrl = filename === 'index.html' ? `${site}/` : `${site}/${filename === 'mini-bridge-robots.html' ? 'bridge-practice.html' : filename}`;
  check(canonical.length === 1 && canonical[0] === expectedUrl, `${filename}: correct HTTPS canonical`);
  const robots = requireMeta('robots');
  if (['mini-bridge-robots.html', 'minibridge-players.html'].includes(filename)) {
    check(/\bnoindex\b/i.test(robots) && /\bfollow\b/i.test(robots), `${filename}: room UI noindex, follow`);
  } else {
    check(/\bindex\b/i.test(robots) && !/\bnoindex\b|\bnofollow\b/i.test(robots), `${filename}: public page indexable`);
    indexableUrls.push(expectedUrl);
  }
  if (filename === 'minibridge-players.html') {
    check(!/data-goatcounter/.test(html), `${filename}: account management excluded from public analytics`);
    check((html.match(/<h1\b/gi) || []).length === 1, `${filename}: one account heading`);
    rows.push({page: filename, title, canonical: canonical[0], robots});
    continue;
  }
  for (const key of ['og:title', 'og:description', 'og:type', 'og:site_name', 'og:url', 'og:locale', 'og:image']) requireMeta(key, 'property');
  check(meta('og:url', 'property')[0] === expectedUrl, `${filename}: Open Graph URL matches canonical`);
  for (const key of ['twitter:card', 'twitter:title', 'twitter:description', 'twitter:image']) requireMeta(key);
  check(/^https:\/\//.test(meta('og:image', 'property')[0] || ''), `${filename}: HTTPS social image`);
  for (const [imageKey, altKey, kind] of [['og:image', 'og:image:alt', 'property'], ['twitter:image', 'twitter:image:alt', 'name']]) {
    const alt = requireMeta(altKey, kind), imageUrl = meta(imageKey, kind)[0] || '';
    if (imageUrl && !imageUrl.includes('logo')) check(alt !== 'Bridge the Future Tutoring logo', `${filename}: ${altKey} describes its non-logo image`);
  }
  for (const aiFile of ['llms.txt', 'llms-full.txt']) {
    check(links.some(link => link.rel === 'alternate' && link.type === 'text/plain' && link.href === `${site}/${aiFile}`), `${filename}: ${aiFile} discovery link`);
  }
  check(links.some(link => link.rel === 'sitemap' && link.href === `${site}/sitemap.xml`), `${filename}: sitemap discovery link`);
  const structuredData = [...head.matchAll(/<script\b([^>]*)>([\s\S]*?)<\/script>/gi)].filter(match => attributes(match[1]).type === 'application/ld+json');
  check(structuredData.length > 0, `${filename}: structured data exists`);
  const types = [];
  for (const [index, match] of structuredData.entries()) {
    try {
      const data = JSON.parse(match[2]);
      check(data && typeof data === 'object', `${filename}: JSON-LD ${index + 1} is an object`);
      check(data['@context'] === 'https://schema.org', `${filename}: JSON-LD ${index + 1} schema.org context`);
      types.push(...(data['@graph'] || [data]).flatMap(item => item['@type'] || []));
    } catch { check(false, `${filename}: JSON-LD ${index + 1} parses`); }
  }
  check(types.length > 0, `${filename}: structured data identifies its type`);
  if (filename === 'bridge-practice.html') {
    const guide = html.match(/<section\b[^>]*id="minibridge-guide"[^>]*>([\s\S]*?)<\/section>/i)?.[1] || '';
    const visibleText = decode(guide.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' '));
    const faq = structuredData.map(match => JSON.parse(match[2])).find(data => data['@type'] === 'FAQPage');
    check(faq?.mainEntity?.length === (guide.match(/class="practice-question"/g) || []).length, `${filename}: all visible FAQ answers represented`);
    for (const question of faq?.mainEntity || []) {
      check(visibleText.includes(question.name), `${filename}: FAQ question is visible in the guide`);
      check(visibleText.includes(question.acceptedAnswer.text), `${filename}: FAQ answer matches visible guide text`);
    }
  }
  const h1 = [...html.matchAll(/<h1\b[^>]*>([\s\S]*?)<\/h1>/gi)].map(match => decode(match[1].replace(/<[^>]+>/g, '')));
  check(h1.length === 1 && Boolean(h1[0]), `${filename}: exactly one meaningful H1`);
  const goats = [...html.matchAll(/<script\b[^>]*>/gi)].map(match => attributes(match[0])).filter(script => 'data-goatcounter' in script);
  check(goats.length === 1, `${filename}: exactly one GoatCounter loader`);
  const goat = goats[0] || {};
  check(goat['data-goatcounter'] === 'https://caspergu.goatcounter.com/count', `${filename}: existing GoatCounter account`);
  check(goat.src === 'https://gc.zgo.at/count.js' && 'async' in goat, `${filename}: asynchronous HTTPS GoatCounter script`);
  const analyticsPath = filename === 'index.html' ? '/' : `/${filename}`;
  try { check(JSON.parse(goat['data-goatcounter-settings'] || '{}').path === analyticsPath, `${filename}: analytics path excludes query and fragment`); }
  catch { check(false, `${filename}: analytics settings parse`); }
  rows.push({page: filename, title, h1: h1.join(' / '), canonical: canonical[0] || '', goat: goats.length, jsonld: types.join(', ')});
}

const sitemap = await readFile(path.join(root, 'sitemap.xml'), 'utf8');
const sitemapUrls = [...sitemap.matchAll(/<loc>(.*?)<\/loc>/g)].map(match => match[1]);
check(new Set(sitemapUrls).size === sitemapUrls.length, 'Sitemap has no duplicate URLs');
for (const url of indexableUrls) check(sitemapUrls.includes(url), `Sitemap includes ${new URL(url).pathname}`);
for (const url of sitemapUrls) check(indexableUrls.includes(url), `Sitemap lists only indexable canonical HTML pages: ${url}`);
check(!sitemapUrls.some(url => url.includes('mini-bridge-robots.html')), 'Bare redirecting table URL excluded from sitemap');
check(!sitemapUrls.some(url => url.includes('minibridge-players.html')), 'Account management excluded from sitemap');
const llms = await readFile(path.join(root, 'llms.txt'), 'utf8');
const fullLlms = await readFile(path.join(root, 'llms-full.txt'), 'utf8');
for (const [filename, content] of [['llms.txt', llms], ['llms-full.txt', fullLlms]]) {
  check(/MiniBridge/.test(content) && content.includes(`${site}/bridge-practice.html`), `${filename}: current MiniBridge landing page reference`);
  for (const url of indexableUrls) check(content.includes(url), `${filename}: public canonical page ${new URL(url).pathname}`);
  check(!content.includes('\uFFFD'), `${filename}: UTF-8 text has no replacement characters`);
}
const home = await readFile(path.join(root, 'index.html'), 'utf8');
const schema = [...home.matchAll(/<script type="application\/ld\+json">([\s\S]*?)<\/script>/g)].map(m => JSON.parse(m[1]));
const offers = schema.find(node => node.makesOffer).makesOffer;
check(new Set(offers.map(o => o.url)).size === 6, 'Six distinct services');
for (const offer of offers) {
  const slug = new URL(offer.url).pathname.slice(1);
  check(home.includes('href="' + slug + '"') && indexableUrls.includes(offer.url), 'Direct service link ' + slug);
  const page = await readFile(path.join(root, slug), 'utf8');
  check(page.includes('"@id": "' + offer.itemOffered['@id'] + '"'), 'Matching service identity ' + slug);
}
const faq = schema.find(node => node['@type'] === 'FAQPage').mainEntity;
assert.deepEqual(faq.map(q => [q.name, q.acceptedAnswer.text]), [...home.matchAll(/<details>\s*<summary>(.*?)<\/summary>\s*<p>(.*?)<\/p>/g)].map(m => m.slice(1,3)));
const reachable = new Set([site + '/']);
for (const url of reachable) {
  const html = await readFile(path.join(root, new URL(url).pathname.slice(1) || 'index.html'), 'utf8');
  for (const [,href] of html.replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi,'').matchAll(/<a\s[^>]*?href="([^"]+)"/gi)) {
    const dest = new URL(href, url);
    const target = dest.origin + dest.pathname;
    if (indexableUrls.includes(target)) reachable.add(target);
  }
}
for (const url of indexableUrls) check(reachable.has(url), 'No static link path from homepage to ' + url);
if (process.argv.includes('--audit')) {
  console.log(JSON.stringify({pages: files.length, rows, problems}, null, 2));
  process.exit(0);
}
assert.equal(problems.length, 0, `SEO issues:\n${problems.join('\n')}`);
if (process.argv.includes('--static')) {
  console.log(`SEO metadata, social image descriptions, sitemap and AI references passed for ${files.length} pages.`);
  process.exit(0);
}

const require = createRequire(import.meta.url);
let chromium;
try { ({chromium} = require('playwright')); }
catch { ({chromium} = require('C:/Users/muxin/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright')); }
const mime = {'.html': 'text/html', '.js': 'text/javascript', '.mjs': 'text/javascript', '.css': 'text/css', '.png': 'image/png', '.jpg': 'image/jpeg'};
const server = createServer(async (request, response) => {
  try {
    const filename = path.resolve(root, '.' + new URL(request.url, 'http://localhost').pathname);
    if (!filename.startsWith(root + path.sep)) throw new Error('Outside test root');
    const contents = await readFile(filename);
    response.writeHead(200, {'Content-Type': mime[path.extname(filename)] || 'application/octet-stream'});
    response.end(contents);
  } catch { response.writeHead(404); response.end('Not found'); }
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;
let executablePath = process.env.MINIBRIDGE_BROWSER;
if (!executablePath) {
  try { await access(chromium.executablePath()); }
  catch { for (const candidate of ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe']) {
    try { await access(candidate); executablePath = candidate; break; } catch {}
  } }
}
const browser = await chromium.launch({headless: true, ...(executablePath ? {executablePath} : {})});
const mockedGoat = `(() => {
  window.__seoGoatLoads = (window.__seoGoatLoads || 0) + 1;
  const settings = JSON.parse(document.currentScript.getAttribute('data-goatcounter-settings') || '{}');
  window.__seoGoatHits = window.__seoGoatHits || [];
  window.goatcounter = {count: hit => window.__seoGoatHits.push(hit)};
  window.goatcounter.count({path: settings.path || location.pathname + location.search});
})();`;
const realAnalyticsRequests = [];
const preview = process.argv.includes('--preview');
try {
  const reader = await browser.newPage({javaScriptEnabled:false});
  await reader.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
  for (const file of ['index.html', 'bridge-converter.html', ...offers.map(o => new URL(o.url).pathname.slice(1))]) {
    await reader.goto(origin + '/' + file);
    for (const width of [390, 1280]) {
      await reader.setViewportSize({width, height:844});
      assert.ok(await reader.locator('main h1').isVisible(), file);
      assert.ok(await reader.evaluate(() => document.documentElement.scrollWidth <= innerWidth), file + ' overflow at ' + width);
    }
    if (file === 'index.html') assert.equal(await reader.locator('#programs a').count(), 6);
    else assert.ok(await reader.locator('nav[aria-label="Breadcrumb"]').isVisible());
  }
  await reader.close();
  for (const filename of preview ? ['bridge-practice.html', 'wbf-u14-minibridge-championships-2026.html'] : files.filter(file => file !== 'minibridge-players.html')) {
    const page = await browser.newPage();
    await page.route('**/*', async route => {
      const url = new URL(route.request().url());
      if (url.href === 'https://gc.zgo.at/count.js') return route.fulfill({contentType: 'text/javascript', body: mockedGoat});
      if (url.hostname === 'caspergu.goatcounter.com') { realAnalyticsRequests.push(url.href); return route.abort(); }
      if (url.origin !== origin) return route.abort();
      if (url.pathname === '/minibridge-room-api.php') {
        const seats = {north: null, east: null, south: null, west: null};
        return route.fulfill({json: {tables: ['TABLE-1', 'TABLE-2', 'TABLE-3', 'TABLE-4', 'TABLE-5'].map(room => ({room, seats, player_count: 0, in_progress: false})),
          room: 'TABLE-1', seats, player_count: 0, your_seat: null, is_host: false, is_spectator: false, game: null, countdown: 0}});
      }
      return route.continue();
    });
    const query = '?room=TABLE-1&watch=1&name=Private%20Player&email=private%40example.invalid';
    await page.goto(`${origin}/${filename}${query}#private-note`, {waitUntil: 'domcontentloaded'});
    await page.waitForFunction(() => window.__seoGoatLoads === 1);
    const expectedPath = filename === 'index.html' ? '/' : `/${filename}`;
    assert.deepEqual(await page.evaluate(() => window.__seoGoatHits), [{path: expectedPath}], `${filename}: one anonymous pathname count`);
    await page.evaluate(() => history.replaceState(null, '', `${location.pathname}?room=TABLE-2&watch=1&name=Other%20Player#updated`));
    await page.waitForTimeout(filename === 'mini-bridge-robots.html' ? 1300 : 100);
    assert.deepEqual(await page.evaluate(() => ({loads: window.__seoGoatLoads, hits: window.__seoGoatHits})), {loads: 1, hits: [{path: expectedPath}]}, `${filename}: polling/history does not duplicate page views`);
    if (preview) {
      await mkdir(path.join(root, 'tests/artifacts'), {recursive: true});
      for (const viewport of [{width: 1440, height: 900}, {width: 1024, height: 768}, {width: 820, height: 1180}, {width: 390, height: 844}]) {
        await page.setViewportSize(viewport);
        if (filename === 'bridge-practice.html') {
          const faq = await page.locator('script[type="application/ld+json"]').evaluateAll(scripts => scripts.map(script => JSON.parse(script.textContent)).find(data => data['@type'] === 'FAQPage'));
          assert.equal(await page.locator('.practice-question').count(), faq.mainEntity.length, 'Visible FAQ and structured answers match');
          assert.equal(await page.locator('.practice-table[data-room]').count(), 5, 'Five live tables remain present');
          if (viewport.width >= 1024) {
            await page.evaluate(() => scrollTo(0, 0));
            const entry = await page.locator('.practice-table[data-room="TABLE-1"] a').boundingBox();
            assert.ok(entry.y + entry.height <= viewport.height, 'First table entry remains visible without scrolling on desktop');
          }
        }
        const layout = await page.evaluate(() => ({width: innerWidth, scrollWidth: document.documentElement.scrollWidth,
          questions: [...document.querySelectorAll('.practice-question')].map(question => {
            const bounds = question.getBoundingClientRect();
            return {left: bounds.left, right: bounds.right, width: bounds.width};
          })}));
        assert.ok(layout.scrollWidth <= viewport.width, `Guide has no overflow at ${viewport.width}px`);
        assert.ok(layout.questions.every(question => question.left >= 0 && question.right <= layout.width), 'Guide answers stay within the page');
        await page.screenshot({path: path.join(root, `tests/artifacts/${filename.replace('.html', '')}-seo-${viewport.width}x${viewport.height}.png`), fullPage: true});
      }
      const crawlerPage = await browser.newPage({javaScriptEnabled: false});
      await crawlerPage.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
      await crawlerPage.goto(`${origin}/${filename}`);
      assert.equal(await crawlerPage.locator('h1').count(), 1, 'Heading accessible without JavaScript');
      assert.match(await crawlerPage.locator('main').innerText(), /12 December 2026/, 'Event date accessible without JavaScript');
      assert.ok(await crawlerPage.locator('a[href="https://championships.worldbridge.org/under-14"]').count() > 0, 'Official sources accessible without JavaScript');
      await crawlerPage.close();
    }
    await page.close();
  }
  assert.deepEqual(realAnalyticsRequests, [], 'No real analytics events leave this test');
  console.log(preview ? 'MiniBridge practice and WBF guide passed at 1440px, 1024px, 820px and 390px, including desktop table access and JavaScript-disabled crawling; analytics were mocked.' : `SEO metadata, sitemap, AI references, account exclusion and mocked GoatCounter checks passed for ${files.length} pages.`);
} finally {
  await browser.close();
  await new Promise(resolve => server.close(resolve));
}
