import { expect, it } from 'vitest';
import { contributionsText, renderReleaseBody } from './github';

it('číslo má v obou jazycích svůj tvar slova', () => {
  expect([0, 1, 3, 5].map((n) => contributionsText('cs', n))).toEqual([
    '0 příspěvků',
    '1 příspěvek',
    '3 příspěvky',
    '5 příspěvků',
  ]);
  expect([1, 3].map((n) => contributionsText('en', n))).toEqual(['1 contribution', '3 contributions']);
});

it('tučný řádek v poznámkách k vydání není položka seznamu, položka ano', () => {
  expect(renderReleaseBody('**Full Changelog**: a...b\n\n- první **věc**\n* druhá\n\n-5 °C', '')).toBe(
    '<p><strong>Full Changelog</strong>: a...b</p>' +
      '<ul><li>první <strong>věc</strong></li><li>druhá</li></ul>' +
      '<p>-5 °C</p>'
  );
});

it('značky z poznámek zůstanou textem i uvnitř tučného písma', () => {
  expect(renderReleaseBody('**<img src=x onerror=alert(1)>**', '')).toBe(
    '<p><strong>&lt;img src=x onerror=alert(1)&gt;</strong></p>'
  );
});
