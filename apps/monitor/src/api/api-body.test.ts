import { describe, expect, it } from 'vitest';
import { ApiError, apiAnswer, apiBody } from './app-api';

/**
 * apiBody() replaced `res.json().catch(() => ({}))` in every component that
 * calls api.php with its own fetch(). Only a 200 without a JSON object is new:
 * it throws, where `{}` used to read as a save that worked.
 */
const answer = (status: number, body: () => Promise<unknown>) =>
  ({ ok: status >= 200 && status < 300, status, json: body }) as unknown as Response;
const notJson = () => Promise.reject(new SyntaxError('Unexpected token <'));

describe('apiBody', () => {
  it('stránka hostingu s HTTP 200 je chyba, ne prázdný úspěch', async () => {
    await expect(apiBody(answer(200, notJson))).rejects.toBeInstanceOf(ApiError);
    await expect(apiBody(answer(200, notJson))).rejects.toThrow(/HTTP 200/);
  });

  it('JSON bez objektu (null, číslo, text) je také chyba', async () => {
    for (const body of [null, 1, 'ok', true]) {
      await expect(apiBody(answer(200, () => Promise.resolve(body)))).rejects.toThrow(/HTTP 200/);
    }
  });

  it('neúspěšný stav bez JSON vrátí {}, takže volající hlásí HTTP stav jako dřív', async () => {
    await expect(apiBody(answer(502, notJson))).resolves.toEqual({});
  });

  it('JSON objekt projde beze změny, i s chybou serveru', async () => {
    await expect(apiBody(answer(200, () => Promise.resolve({ success: true })))).resolves.toEqual({ success: true });
    await expect(apiBody(answer(400, () => Promise.resolve({ error: 'Neplatné' })))).resolves.toEqual({
      error: 'Neplatné',
    });
  });
});

/** What a form shows when the server refused or failed. */
describe('apiAnswer', () => {
  const body = (status: number, data: unknown) => answer(status, () => Promise.resolve(data));

  it('z odpovědi s kódem i větou vezme větu', async () => {
    const failed = {
      error: 'upload_logo_failed',
      message: 'Logo se nepodařilo uložit. Adresář uploads/ nejde vytvořit.',
    };
    await expect(apiAnswer(body(500, failed))).rejects.toThrow(
      /^Logo se nepodařilo uložit\. Adresář uploads\/ nejde vytvořit\.$/
    );
  });

  it('odmítnutí má větu rovnou v error a pole, kterých se týká', async () => {
    const refused = apiAnswer(body(400, { error: 'Neplatná adresa.', invalidKeys: ['site_url'] }));
    await expect(refused).rejects.toMatchObject({
      message: 'Neplatná adresa.',
      status: 400,
      invalidKeys: ['site_url'],
    });
  });

  it('chyba bez slov řekne aspoň stav a chyba s HTTP 200 je pořád chyba', async () => {
    await expect(apiAnswer(answer(502, notJson))).rejects.toThrow('HTTP 502');
    await expect(apiAnswer(body(200, { error: 'Nic se neuložilo.' }))).rejects.toThrow('Nic se neuložilo.');
  });

  it('dobrou odpověď vrátí tak, jak přišla', async () => {
    await expect(apiAnswer(body(200, { success: true, url: '/x.png' }))).resolves.toEqual({
      success: true,
      url: '/x.png',
    });
  });
});
