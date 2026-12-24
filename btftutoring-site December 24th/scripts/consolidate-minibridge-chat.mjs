import {readdir, readFile, writeFile} from 'node:fs/promises';
import path from 'node:path';
import {fileURLToPath} from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', 'minibridge-chat');
const minuteLog = /^(\d{4}-\d{2}-\d{2}) \d{2}[:_-]\d{2}\.txt$/;

for (const table of await readdir(root, {withFileTypes: true})) {
  if (!table.isDirectory() || !/^TABLE-[1-4]$/.test(table.name)) continue;
  const tableDirectory = path.join(root, table.name);
  const files = (await readdir(tableDirectory)).filter(file => minuteLog.test(file)).sort();
  const dates = new Map();
  for (const file of files) {
    const date = file.match(minuteLog)[1];
    if (!dates.has(date)) dates.set(date, []);
    dates.get(date).push(file);
  }
  for (const [date, sourceFiles] of dates) {
    const destination = path.join(tableDirectory, `${date}.txt`);
    let existing = '';
    try { existing = await readFile(destination, 'utf8'); } catch (error) { if (error.code !== 'ENOENT') throw error; }
    const lines = new Set(existing.split(/\r?\n/).filter(Boolean));
    for (const source of sourceFiles) {
      const content = await readFile(path.join(tableDirectory, source), 'utf8');
      for (const line of content.split(/\r?\n/)) if (line) lines.add(line);
    }
    const ordered = [...lines].sort((left, right) => left.localeCompare(right));
    await writeFile(destination, ordered.length ? `${ordered.join('\n')}\n` : '', 'utf8');
    process.stdout.write(`${table.name}/${date}.txt: ${ordered.length} messages from ${sourceFiles.length} minute files\n`);
  }
}
