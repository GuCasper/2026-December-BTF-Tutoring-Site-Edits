import fs from 'node:fs';
import vm from 'node:vm';

for (const file of ['mini-bridge-robots.html', 'minibridge-players.html']) {
  const html = fs.readFileSync(new URL(`../${file}`, import.meta.url), 'utf8');
  const scripts = [...html.matchAll(/<script(?:\s[^>]*)?>([\s\S]*?)<\/script>/gi)]
    .filter(match => !/type=["']application\/ld\+json["']/i.test(match[0]) && !/\ssrc=/i.test(match[0]));
  for (const [index, match] of scripts.entries()) {
    try { new vm.Script(match[1], { filename: `${file}:inline-${index + 1}` }); }
    catch (error) { throw new Error(`${file} inline script ${index + 1}: ${error.message}`); }
  }
}

console.log('Inline browser scripts parse successfully.');
