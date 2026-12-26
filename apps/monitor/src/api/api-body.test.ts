import { describe, expect, it } from 'vitest';
import { ApiError, apiBody } from './app-api';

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
