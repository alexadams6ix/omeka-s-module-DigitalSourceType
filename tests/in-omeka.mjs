// Uses the module in a fresh Omeka S the way a person does, in a browser.
// node tests/in-omeka.mjs <address> <key of the API> <password> <folder with pictures> <folder for screenshots>
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import puppeteer from 'puppeteer-core';

const [site, key, password, pictures, screenshots] = process.argv.slice(2);
const PROPERTY = 'Iptc4xmpExt:DigitalSourceType';
const LIST = 'http://cv.iptc.org/newscodes/digitalsourcetype/';

async function api(path, options) {
  const response = await fetch(`${site}/api/${path}${path.includes('?') ? '&' : '?'}${key}`, options);
  const answer = await response.json();
  assert.ok(response.ok, `${path}: ${JSON.stringify(answer)}`);
  return answer;
}

async function upload(name, values = {}) {
  const form = new FormData();
  form.append('data', JSON.stringify({ 'o:media': [{ 'o:ingester': 'upload', file_index: '0', ...values }] }));
  form.append('file[0]', new Blob([await readFile(`${pictures}/${name}`)]), name);
  return (await api('items', { method: 'POST', body: form }))['o:media'][0]['o:id'];
}

async function sourceTypes(media) {
  const values = (await api(`media/${media}`))[PROPERTY] ?? [];
  return values.map((value) => [
    value['@id'].replace(LIST, ''),
    value['o:label'],
    value['@annotation']?.['dcterms:source']?.[0]['@value'],
  ]);
}

async function check(what, media, ...expected) {
  assert.deepEqual(await sourceTypes(media), expected, what);
  console.log(`ok  ${what}`);
}

const browser = await puppeteer.launch({ executablePath: process.env.CHROME ?? '/usr/bin/google-chrome', args: ['--no-sandbox'] });
const page = await browser.newPage();
await page.setViewport({ width: 1280, height: 860 });
const press = (selector) => Promise.all([page.waitForNavigation(), page.$eval(selector, (button) => button.click())]);
const look = (name) => page.screenshot({ path: `${screenshots}/${name}.png`, fullPage: true });

const json = { 'Content-Type': 'application/json' };
await api('sites', { method: 'POST', headers: json, body: JSON.stringify({ 'o:title': 'Test', 'o:slug': 'test', 'o:theme': 'default', 'o:is_public': true }) });

const old = { ai: await upload('made-with-ai.png'), signed: await upload('signed.jpg'), nothing: await upload('says-nothing.jpg') };
await check('nothing is written without the module', old.ai);

await page.goto(`${site}/login`);
await page.type('#email', 'test@example.com');
await page.type('#password', password);
await press('[type=submit]');
await page.goto(`${site}/admin/module`);
await press('form[action*="install?id=DigitalSourceType"] :is(button, [type=submit])');
assert.match(page.url(), /module\/configure\?id=DigitalSourceType/);
await look('1-settings');
assert.equal(await page.$eval('#digital_source_type_property', (select) => select.selectedOptions[0].textContent.trim()), 'Digital Source Type');
console.log('ok  installed, and the property is there and chosen');

const made = ['trainedAlgorithmicMedia', 'Created using Generative AI'];
const signed = await upload('signed.jpg');
await check('Content Credentials', signed, [...made, 'Content Credentials']);
await check('IPTC', await upload('made-with-ai.png'), [...made, 'IPTC photo metadata']);
await check('changed with AI', await upload('changed-with-ai.png'), ['compositeWithTrainedAlgorithmicMedia', 'Edited using Generative AI', 'Stable Diffusion settings']);
await check('a scan of a negative, TIFF', await upload('negative.tif'), ['negativeFilm', 'Digitised from a transparent negative', 'IPTC photo metadata']);
await check('a picture that says nothing', await upload('says-nothing.jpg'));
await upload('cut-off.png');
console.log('ok  a broken picture does not stop the upload');

const [property] = await api(`properties?term=${PROPERTY}`);
const own = await upload('signed.jpg', { [PROPERTY]: [{ type: 'uri', property_id: property['o:id'], '@id': `${LIST}digitalArt`, 'o:label': 'Digital art' }] });
await check('what a person wrote stays', own, ['digitalArt', 'Digital art', undefined]);

await page.$eval('#read_existing', (box) => box.click());
await press('#page-actions button');
let job;
do {
  await new Promise((resolve) => setTimeout(resolve, 1000));
  [job] = await api('jobs?sort_by=id&sort_order=desc&per_page=1');
} while (['starting', 'in_progress'].includes(job['o:status']));
assert.equal(job['o:status'], 'completed');
await page.goto(`${site}/admin/job/${job['o:id']}/log`);
const log = await page.$eval('body', (body) => body.innerText.trim());
// The three old ones, and the two new ones that say nothing.
assert.match(log, /5 pictures read, 2 of them say how they were made\./, log);
await check('read later: IPTC', old.ai, [...made, 'IPTC photo metadata']);
await check('read later: Content Credentials', old.signed, [...made, 'Content Credentials']);
await check('read later: a picture that says nothing', old.nothing);

const found = await api(`media?property[0][property]=${PROPERTY}&property[0][type]=eq&property[0][text]=${LIST}trainedAlgorithmicMedia`);
assert.equal(found.length, 4);
console.log('ok  the search finds the pictures that were made with AI');

await page.goto(`${site}/admin/media/${old.signed}`);
await look('2-admin');
await page.goto(`${site}/s/test/media/${signed}`);
await look('3-visitors');
assert.match(await page.$eval('body', (body) => body.innerText), /Digital Source Type\s+Created using Generative AI/);
console.log('ok  visitors see the term');

await page.goto(`${site}/admin/module`);
await page.$eval('[data-sidebar-content-url*="DigitalSourceType"].o-icon-uninstall', (link) => link.click());
await page.waitForSelector('#sidebar-confirm [type=submit]');
await press('#sidebar-confirm [type=submit]');
await check('the values stay when the module goes', signed, [...made, 'Content Credentials']);
await check('and nothing is written any more', await upload('signed.jpg'));

await browser.close();
