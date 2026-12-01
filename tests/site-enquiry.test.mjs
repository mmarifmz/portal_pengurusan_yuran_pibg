import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import assert from 'node:assert/strict';

const page = readFileSync(new URL('../docs/index.html', import.meta.url), 'utf8');

test('sales page keeps enquiry details off public GitHub issues', () => {
    assert.doesNotMatch(page, /github\.com\/[^"\s]*\/issues(?:\/|\?)/i);
    assert.doesNotMatch(page, /isu GitHub|Permintaan dibuka di GitHub/i);
});

test('school enquiry CTAs lead to the private intake guidance', () => {
    const anchors = [...page.matchAll(/href="#hubungi"/g)];
    assert.equal(anchors.length, 2);
    assert.match(page, /<section[^>]+id="hubungi"/);
    assert.match(page, /href="https:\/\/avanteintel\.com\/inquiry"/);
    assert.doesNotMatch(page, /https:\/\/avanteintel\.com\/inquiry\?/);
    assert.match(page, /Jangan sertakan nama atau data murid, resit, butiran transaksi/);
});

test('the static page does not collect personal data or submit across origins', () => {
    assert.doesNotMatch(page, /<form\b/i);
    assert.doesNotMatch(page, /<script\b/i);
});
