import test from "node:test";
import assert from "node:assert/strict";
import { TEXT, LANGUAGES, DEFAULT_LANG } from "./i18n.js";

test("all languages have the same keys", () => {
  const base = Object.keys(TEXT.vi).sort();
  for (const { code } of LANGUAGES) {
    assert.deepEqual(Object.keys(TEXT[code]).sort(), base);
  }
});

test("default language is Vietnamese", () => {
  assert.equal(DEFAULT_LANG, "vi");
  assert.ok(TEXT[DEFAULT_LANG]);
});
