import {readdir, readFile, writeFile} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';
import path from 'node:path';

// Keep static metadata in the HTML so crawlers do not need to execute JavaScript.
const root = path.resolve(fileURLToPath(new URL('..', import.meta.url)));
const origin = 'https://btftutoring.ca';
const organization = `${origin}/#organization`, website = `${origin}/#website`;
const changes = {
  'bridge-practice.html': {title: 'MiniBridge Practice Online | WBF U14 Preparation | BTF', description: 'Play MiniBridge online with robots or friends. Learn the rules, review hands, and prepare for the WBF U14 MiniBridge Championships on 12 December 2026.'},
  'mini-bridge-robots.html': {title: 'MiniBridge Live Table & Spectator Mode | Bridge the Future Tutoring', description: 'Play WBF Standard MiniBridge or watch all four hands at a live table. Review tricks, NS/EW scores and DDS optimal analysis when the board finishes.'},
  'bridge-converter.html': {description: 'Convert BBO LIN and IntoBridge PBN files. Browse world championship hand records and generate LIN/PDF training sets with 30-day repeat protection.'},
  '2024-wroclaw-hand-records.html': {description: 'Download LIN and PDF hand records from the 8th World Youth Transnational Championships in Wroclaw, organized by day and teams or pairs sessions.'},
  '2024-buenos-aires-hand-records.html': {description: 'Download LIN and PDF hand records from the 16th World Bridge Games in Buenos Aires, organized from qualification through the final.'}
};
const questions = [
  {question: 'How can I practise against robots?', answer: 'Choose Table 1 for basic robots, Table 2 for the MIT bridge-engine strategy adapted for beginner-to-intermediate practice, Tables 3–4 for DDS robot play, or Table 5 for dedicated declarer training.'},
  {question: 'Can four people play together?', answer: 'Yes. Choose a table, copy its invite link, and send it to the other three players. Each person selects an open seat, and the table starts a shared five-second countdown when all four seats are occupied.'},
  {question: 'How is declarer chosen in WBF MiniBridge?', answer: 'Players count high-card points. The partnership with more points declares, and its player with the most points chooses the contract after seeing Dummy. A 20–20 partnership total is redealt.'},
  {question: 'What does the completed-board review show?', answer: 'The review shows all four original hands, the tricks won by each seat, NS and EW scores, and the contract result. DDS analysis shows the tricks available with best play from all four hands and the par contracts.'}
];
const escape = value => String(value).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const decode = value => value.replace(/&amp;/g, '&').replace(/&quot;/g, '"').replace(/&#39;|&apos;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>');
const attrs = tag => Object.fromEntries([...tag.matchAll(/([\w:-]+)\s*=\s*(["'])([\s\S]*?)\2/g)].map(match => [match[1].toLowerCase(), decode(match[3])]));
const metaValue = (head, key) => [...head.matchAll(/<meta\b[^>]*>/gi)].map(match => attrs(match[0])).find(attr => attr.name === key || attr.property === key)?.content;
function setMeta(head, attribute, key, value) {
  const tag = `<meta ${attribute}="${key}" content="${escape(value)}">`;
  let found = false;
  head = head.replace(/<meta\b[^>]*>/gi, match => {const attr = attrs(match); if (attr[attribute] !== key) return match; if (found) return ''; found = true; return tag;});
  return found ? head : `${head}\n  ${tag}`;
}
function setLink(head, rel, href, extra = '') {
  const tag = `<link rel="${rel}"${extra} href="${href}">`; let found = false;
  head = head.replace(/<link\b[^>]*>/gi, match => {if (attrs(match).rel !== rel) return match; if (found) return ''; found = true; return tag;});
  return found ? head : `${head}\n  ${tag}`;
}
const script = data => `<script type="application/ld+json">\n${JSON.stringify(data, null, 2).replace(/</g, '\\u003c')}\n  </script>`;
let count = 0;
for (const file of (await readdir(root)).filter(file => file.endsWith('.html')).sort()) {
  let html = await readFile(path.join(root, file), 'utf8');
  const closing = html.search(/<\/head>/i);
  if (closing < 0) throw new Error(`Missing head: ${file}`);
  let head = html.slice(0, closing), body = html.slice(closing);
  // Account management is excluded from indexing and public analytics.
  if (file === 'minibridge-players.html') {
    head = setMeta(head, 'name', 'description', 'Sign in to manage your MiniBridge player profile, practice history and account settings.');
    for (const bot of ['robots', 'googlebot', 'bingbot']) head = setMeta(head, 'name', bot, 'noindex, follow');
    head = setLink(head, 'canonical', `${origin}/${file}`);
    body = body.replace(/\s*<script\b[^>]*data-goatcounter=[^>]*>[\s\S]*?<\/script>/gi, '');
    await writeFile(path.join(root, file), `${head.trimEnd()}\n</head>${body.replace(/^<\/head>/i, '')}`, 'utf8');
    count++;
    continue;
  }
  if (file === 'mini-bridge-robots.html') {
    head = head.replace(/\.game-title strong\{/g, '.game-title h1{margin:0;color:inherit;font-family:inherit;font-weight:800;letter-spacing:normal;line-height:inherit;');
    head = head.replace(/\.login-card h1/g, '.login-card h2').replace(/\.phone-block-card h1/g, '.phone-block-card h2');
    body = body.replace('<h1>Enter the table</h1>', '<h2>Enter the table</h2>').replace('<h1>Phone access is not supported</h1>', '<h2>Phone access is not supported</h2>');
    body = body.replace('<div class="game-title"><strong>MiniBridge (WBF Standard)</strong>', '<div class="game-title"><h1>MiniBridge (WBF Standard)</h1>');
  }
  const title = changes[file]?.title || decode(head.match(/<title>([\s\S]*?)<\/title>/i)[1]);
  const description = changes[file]?.description || metaValue(head, 'description');
  if (!description) throw new Error(`Missing description: ${file}`);
  const canonical = `${origin}/${file === 'index.html' ? '' : file === 'mini-bridge-robots.html' ? 'bridge-practice.html' : file}`;
  const pageUrl = `${origin}/${file === 'index.html' ? '' : file}`;
  head = head.replace(/<title>[\s\S]*?<\/title>/i, `<title>${escape(title)}</title>`);
  head = setMeta(head, 'name', 'description', description);
  const robots = file === 'mini-bridge-robots.html' ? 'noindex, follow' : 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1';
  for (const bot of ['robots', 'googlebot', 'bingbot']) head = setMeta(head, 'name', bot, robots);
  head = setMeta(head, 'name', 'author', 'Bridge the Future Tutoring');
  head = setLink(head, 'canonical', canonical);
  head = setLink(head, 'sitemap', `${origin}/sitemap.xml`, ' type="application/xml"');
  for (const [key, value] of Object.entries({title, description, type: metaValue(head, 'og:type') || 'website', site_name: 'Bridge the Future Tutoring', url: canonical, locale: 'en_CA'})) head = setMeta(head, 'property', `og:${key}`, value);
  const image = metaValue(head, 'og:image') || `${origin}/bridge-the-future-logo.jpg`;
  const imageAlt = image.includes('casper-profile') ? 'Casper Gu, founder of Bridge the Future Tutoring' : image.includes('muxin-gu') ? 'Muxin Gu with a Math Kangaroo medal' : image.includes('nabc-bulletin') ? "July 19, 2026 NABC Bulletin article reporting the Canadian team's Youth Swiss victory" : 'Bridge the Future Tutoring logo';
  head = setMeta(head, 'property', 'og:image', image);
  head = setMeta(head, 'property', 'og:image:alt', imageAlt);
  for (const [key, value] of Object.entries({card: metaValue(head, 'twitter:card') || 'summary_large_image', title, description, image, 'image:alt': imageAlt})) head = setMeta(head, 'name', `twitter:${key}`, value);
  // Replace both discovery links together, leaving one copy of each.
  head = head.replace(/<link\b[^>]*>/gi, match => attrs(match).rel === 'alternate' && /\/llms(?:-full)?\.txt$/.test(attrs(match).href || '') ? '' : match);
  head += `\n  <link rel="alternate" type="text/plain" href="${origin}/llms.txt" title="Site facts and public page directory">\n  <link rel="alternate" type="text/plain" href="${origin}/llms-full.txt" title="Detailed site reference">`;
  let mainEntity = null, hasPage = false;
  let practiceApplication;
  if (file === 'bridge-practice.html') head = head.replace(/<script\b[^>]*type=["']application\/ld\+json["'][^>]*>([\s\S]*?)<\/script>/gi, (match, source) => {
    const data = JSON.parse(source);
    if (data['@id'] === `${pageUrl}#application`) practiceApplication = data;
    return [`${pageUrl}#application`, `${pageUrl}#faq`].includes(data['@id']) ? '' : match;
  });
  head = head.replace(/<script\b[^>]*type=["']application\/ld\+json["'][^>]*>([\s\S]*?)<\/script>/gi, (match, source) => {
    const entity = JSON.parse(source), types = [].concat(entity['@type'] || []);
    let suffix = types.includes('WebSite') ? 'website' : types.includes('EducationalOrganization') || types.includes('LocalBusiness') ? 'organization' : types.includes('FAQPage') ? 'faq' : types.includes('CollectionPage') || types.includes('WebPage') ? 'webpage' : types.includes('Service') ? 'service' : types.includes('Person') ? 'person' : types.includes('WebApplication') ? 'application' : 'article';
    entity['@id'] ||= suffix === 'website' ? website : suffix === 'organization' ? organization : `${pageUrl}#${suffix}`;
    if (suffix === 'webpage') {hasPage = true; entity.description = description; entity.isPartOf = {'@id': website}; entity.publisher = {'@id': organization}; entity.inLanguage = 'en-CA'; if (types.includes('WebPage')) {entity.name = title; entity.url = canonical;}}
    if (entity.publisher && typeof entity.publisher === 'object') entity.publisher['@id'] ||= organization;
    if (entity.provider?.name === 'Bridge the Future Tutoring') entity.provider['@id'] ||= organization;
    if (!['website', 'webpage', 'faq'].includes(suffix)) mainEntity ||= entity['@id'];
    return script(entity);
  });
  if (file === 'bridge-practice.html') {
    // The visible guide owns its wording and layout. Preserve editorial changes
    // and derive the FAQ from the same answers when refreshing metadata.
    const existingGuide = body.match(/<section\b[^>]*id="minibridge-guide"[^>]*>[\s\S]*?<\/section>/i)?.[0];
    const pageQuestions = existingGuide ? [...existingGuide.matchAll(/<div\b[^>]*class="practice-question"[^>]*>[\s\S]*?<h3\b[^>]*>([\s\S]*?)<\/h3>[\s\S]*?<p\b[^>]*>([\s\S]*?)<\/p>[\s\S]*?<\/div>/gi)].map(match => ({
      question: decode(match[1].replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim()),
      answer: decode(match[2].replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim())
    })) : questions;
    if (!pageQuestions.length || pageQuestions.some(item => !item.question || !item.answer)) throw new Error('MiniBridge guide is missing its visible questions or answers');
    head += `\n  ${script(practiceApplication || {'@context': 'https://schema.org', '@type': 'WebApplication', '@id': `${pageUrl}#application`, name: 'MiniBridge (WBF Standard)', url: pageUrl, applicationCategory: 'GameApplication', operatingSystem: 'Web browser', browserRequirements: 'Requires JavaScript, an internet connection and a desktop or tablet browser.', publisher: {'@id': organization}, featureList: ['Five fixed live tables with seat names', 'Dedicated declarer training with three DDS robots', 'High-card-point declarer selection at Tables 1–4', 'Live four-hand spectator mode', 'Completed-board tricks, NS/EW scores and DDS analysis', 'Completed-board PBN export and Table 9 card-by-card replay']})}`;
    head += `\n  ${script({'@context': 'https://schema.org', '@type': 'FAQPage', '@id': `${pageUrl}#faq`, mainEntity: pageQuestions.map(item => ({'@type': 'Question', name: item.question, acceptedAnswer: {'@type': 'Answer', text: item.answer}}))})}`;
    mainEntity = `${pageUrl}#application`;
    if (!/<style\b[^>]*id="minibridge-guide-styles"/i.test(head)) head += '\n  <style id="minibridge-guide-styles">.practice-guide h2{font-size:clamp(1.8rem,3vw,2.5rem);white-space:nowrap}.practice-questions{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}.practice-question{padding:22px;border:1px solid #dce3df;border-radius:12px;background:#fff}.practice-question h3{margin:0 0 10px;font-size:1.1rem}.practice-question p{margin:0;color:#52635d;line-height:1.6}@media(max-width:850px){.practice-questions{grid-template-columns:1fr}}@media(max-width:620px){.practice-guide h2{white-space:normal}}</style>';
    if (!existingGuide) {
      const guide = `<section class="section practice-guide" id="minibridge-guide" aria-labelledby="minibridge-guide-heading"><h2 id="minibridge-guide-heading">How to Use MiniBridge for Practice</h2><div class="practice-questions">${pageQuestions.map(item => `<div class="practice-question"><h3>${escape(item.question)}</h3><p>${escape(item.answer)}</p></div>`).join('')}</div></section>`;
      body = body.replace(/<\/main>/i, `${guide}\n  </main>`);
    }
  }
  if (!hasPage) head += `\n  ${script({'@context': 'https://schema.org', '@type': 'WebPage', '@id': `${pageUrl}#webpage`, url: canonical, name: title, description, inLanguage: 'en-CA', isPartOf: {'@id': website}, publisher: {'@id': organization}, ...(mainEntity ? {mainEntity: {'@id': mainEntity}} : {})})}`;
  // A single HTTPS loader per page; grouping pageviews never records room or name queries.
  body = body.replace(/\s*<script\b[^>]*data-goatcounter=[^>]*>[\s\S]*?<\/script>/gi, '');
  const trackingPath = file === 'index.html' ? '/' : `/${file}`;
  body = body.replace(/<\/body>/i, `  <script data-goatcounter="https://caspergu.goatcounter.com/count" data-goatcounter-settings='${JSON.stringify({path: trackingPath})}' async src="https://gc.zgo.at/count.js"></script>\n</body>`);
  html = `${head.trimEnd()}\n</head>${body.replace(/^<\/head>/i, '')}`;
  await writeFile(path.join(root, file), html, 'utf8'); count++;
}
console.log(`Updated static SEO, structured data and GoatCounter on ${count} HTML pages.`);
