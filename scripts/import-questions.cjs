const { readFileSync, writeFileSync } = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const web = path.resolve(__dirname, '../../webapp/dist');
const html = readFileSync(path.join(web, 'index.html'), 'utf8');
const start = html.indexOf('const IMAGES =');
const end = html.indexOf('const PHOTO_FALLBACKS', start);
if (start < 0 || end < 0) throw new Error('Legacy question catalogue not found');

const context = vm.createContext({ window: {} });
vm.runInContext(readFileSync(path.join(web, 'question-packs.js'), 'utf8'), context);
const questions = vm.runInContext(html.slice(start, end) + '\nQUESTIONS', context);
const ids = new Set();

for (const question of questions) {
  if (!question.id || ids.has(question.id) || !['europe', 'world'].includes(question.pack) ||
      !question.prompt || question.options?.length !== 4 ||
      !Number.isInteger(question.answer) || !question.options[question.answer]) {
    throw new Error(`Invalid question ${question.id}`);
  }
  ids.add(question.id);
}

writeFileSync(path.resolve(__dirname, '../database/seeders/questions.json'),
  `[\n${questions.map(question => JSON.stringify(question)).join(',\n')}\n]\n`);
console.log(`Exported ${questions.length} questions`);
