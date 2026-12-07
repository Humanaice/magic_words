import { describe, expect, it, vi } from 'vitest';
import { HttpLeaderboard } from './http';
import { createLeaderboard } from './index';
import { LocalLeaderboard } from './local';
import { cleanNickname, validateNewScore } from './types';

function memoryStorage() {
  const data = new Map<string, string>();
  return {
    getItem: (key: string) => data.get(key) ?? null,
    setItem: (key: string, value: string) => void data.set(key, value),
  };
}

describe('LocalLeaderboard', () => {
  it('returns the top scores of a mode, highest first', async () => {
    const board = new LocalLeaderboard(memoryStorage());
    await board.submit({ nickname: 'ana', score: 30, mode: 'stairs' });
    await board.submit({ nickname: 'bia', score: 90, mode: 'stairs' });
    await board.submit({ nickname: 'caio', score: 60, mode: 'random' });
    await board.submit({ nickname: 'davi', score: 50, mode: 'stairs' });

    const top = await board.top('stairs', 2);
    expect(top.map((e) => [e.nickname, e.score])).toEqual([
      ['bia', 90],
      ['davi', 50],
    ]);
    expect((await board.top('random', 10)).map((e) => e.nickname)).toEqual(['caio']);
  });

  it('ignores corrupted storage', async () => {
    const storage = memoryStorage();
    storage.setItem('magic-words:scores:v1', '{not json');
    expect(await new LocalLeaderboard(storage).top('stairs', 10)).toEqual([]);
    storage.setItem('magic-words:scores:v1', JSON.stringify([{ nickname: 1 }]));
    expect(await new LocalLeaderboard(storage).top('stairs', 10)).toEqual([]);
  });
});

describe('validation', () => {
  it('cleans nicknames', () => {
    expect(cleanNickname('  Wil\u0000low   da  Silva ')).toBe('Willow da Silva');
  });

  it('validates nickname length, score range and mode', () => {
    expect(validateNewScore({ nickname: 'Willow', score: 120, mode: 'stairs' })).toBeNull();
    expect(validateNewScore({ nickname: '', score: 120, mode: 'stairs' })).not.toBeNull();
    expect(validateNewScore({ nickname: 'x'.repeat(21), score: 1, mode: 'stairs' })).not.toBeNull();
    expect(validateNewScore({ nickname: 'a', score: -1, mode: 'random' })).not.toBeNull();
    expect(validateNewScore({ nickname: 'a', score: 1.5, mode: 'random' })).not.toBeNull();
    expect(validateNewScore({ nickname: 'a', score: 1, mode: 'hard' as 'random' })).not.toBeNull();
  });
});

describe('HttpLeaderboard', () => {
  it('fetches top scores with mode and limit query parameters', async () => {
    const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(
      new Response(
        JSON.stringify({
          entries: [
            { id: '1', nickname: 'Willow', score: 250, mode: 'stairs', createdAt: '2026-12-06T12:00:00.000Z' },
            { id: 2, bad: true },
          ],
        }),
        { status: 200, headers: { 'Content-Type': 'application/json' } },
      ),
    );
    const board = new HttpLeaderboard('./api/scores.php', fetchMock);
    const entries = await board.top('stairs', 10);

    expect(fetchMock).toHaveBeenCalledWith('./api/scores.php?mode=stairs&limit=10', {
      method: 'GET',
      headers: { Accept: 'application/json' },
    });
    expect(entries).toEqual([
      { id: '1', nickname: 'Willow', score: 250, mode: 'stairs', createdAt: '2026-12-06T12:00:00.000Z' },
    ]);
  });

  it('submits scores as JSON POST', async () => {
    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValue(new Response(JSON.stringify({ ok: true }), { status: 201 }));
    const board = new HttpLeaderboard('./api/scores.php', fetchMock);

    await board.submit({ nickname: 'Willow', score: 120, mode: 'random' });

    expect(fetchMock).toHaveBeenCalledWith('./api/scores.php', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      body: JSON.stringify({ nickname: 'Willow', score: 120, mode: 'random' }),
    });
  });

  it('surfaces server error messages (e.g. rate limit 429)', async () => {
    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValue(new Response(JSON.stringify({ error: 'Muitos envios seguidos.' }), { status: 429 }));
    const board = new HttpLeaderboard('./api/scores.php', fetchMock);

    await expect(board.submit({ nickname: 'Willow', score: 120, mode: 'stairs' })).rejects.toThrow(
      'Muitos envios seguidos.',
    );
  });

  it('reports friendly error on network failure or malformed response', async () => {
    const offlineFetch = vi.fn<typeof fetch>().mockRejectedValue(new TypeError('Failed to fetch'));
    await expect(new HttpLeaderboard('./api/scores.php', offlineFetch).top('stairs', 10)).rejects.toThrow(
      'Não foi possível conectar ao servidor do placar.',
    );

    const badJsonFetch = vi.fn<typeof fetch>().mockResolvedValue(new Response('not json', { status: 200 }));
    await expect(new HttpLeaderboard('./api/scores.php', badJsonFetch).top('stairs', 10)).rejects.toThrow(
      'Resposta inválida do servidor do placar.',
    );
  });
});

describe('createLeaderboard', () => {
  it('uses the local backend without online variables', () => {
    expect(createLeaderboard({} as ImportMetaEnv).kind).toBe('local');
  });

  it('uses HttpLeaderboard when VITE_LEADERBOARD_API_URL is set (and prefers it over Supabase)', () => {
    const env = {
      VITE_LEADERBOARD_API_URL: './api/scores.php',
      VITE_SUPABASE_URL: 'https://x.supabase.co',
      VITE_SUPABASE_ANON_KEY: 'key',
    } as ImportMetaEnv;
    expect(createLeaderboard(env).kind).toBe('api');
  });

  it('uses Supabase when both Supabase variables are set and no API URL is given', () => {
    const env = { VITE_SUPABASE_URL: 'https://x.supabase.co', VITE_SUPABASE_ANON_KEY: 'key' } as ImportMetaEnv;
    expect(createLeaderboard(env).kind).toBe('supabase');
  });
});
