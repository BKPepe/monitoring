import { describe, expect, it } from 'vitest';
import { certificateProblem } from '@/lib/certificate';

const t = (_key: string, fallback: string) => fallback;

describe('certificateProblem', () => {
  it('řekne vadu a server, který ji má', () => {
    expect(certificateProblem('name', 'www.example.cz', t)).toBe('Je vystavený na jiné jméno (www.example.cz)');
    expect(certificateProblem('issuer', null, t)).toBe('Nepodařilo se ověřit vydavatele');
  });

  it('u certifikátu bez vady, neověřovaného a neznámého nic neříká', () => {
    for (const state of ['ok', 'off', null, undefined, 'constructor', 'neco nového', 7]) {
      expect(certificateProblem(state, 'www.example.cz', t)).toBeNull();
    }
  });
});
