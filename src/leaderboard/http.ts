import type { GameModeId } from '../game/types';
import type { LeaderboardBackend, NewScore, ScoreEntry } from './types';

function isScoreEntry(value: unknown): value is ScoreEntry {
  if (typeof value !== 'object' || value === null) return false;
  const v = value as Record<string, unknown>;
  return (
    typeof v.id === 'string' &&
    typeof v.nickname === 'string' &&
    typeof v.score === 'number' &&
    (v.mode === 'stairs' || v.mode === 'random') &&
    typeof v.createdAt === 'string'
  );
}

function buildQueryUrl(endpoint: string, params: Record<string, string>): string {
  const qs = new URLSearchParams(params).toString();
  const separator = endpoint.includes('?') ? '&' : '?';
  return `${endpoint}${separator}${qs}`;
}

async function readErrorMessage(response: Response): Promise<string | null> {
  try {
    const body: unknown = await response.json();
    if (typeof body === 'object' && body !== null && typeof (body as Record<string, unknown>).error === 'string') {
      const msg = ((body as Record<string, unknown>).error as string).trim();
      return msg || null;
    }
  } catch {
    // Non-JSON error body (e.g. proxy 502 HTML page).
  }
  return null;
}

/**
 * Online leaderboard backed by a self-hosted HTTP endpoint (e.g. ./api/scores.php).
 * Expects:
 *   GET  <endpoint>?mode=stairs|random&limit=10  -> { entries: ScoreEntry[] }
 *   POST <endpoint>  JSON { nickname, score, mode } -> { ok: true }
 */
export class HttpLeaderboard implements LeaderboardBackend {
  readonly kind = 'api' as const;
  readonly description = 'Placar online: pontuações de todos os jogadores.';

  constructor(
    private readonly endpoint: string,
    private readonly fetchImpl: typeof fetch = (...args) => fetch(...args),
  ) {}

  async top(mode: GameModeId, limit: number): Promise<ScoreEntry[]> {
    const url = buildQueryUrl(this.endpoint, { mode, limit: String(limit) });
    let response: Response;
    try {
      response = await this.fetchImpl(url, {
        method: 'GET',
        headers: { Accept: 'application/json' },
      });
    } catch {
      throw new Error('Não foi possível conectar ao servidor do placar.');
    }

    if (!response.ok) {
      const serverMessage = await readErrorMessage(response);
      throw new Error(serverMessage ?? `Não foi possível carregar o placar online (HTTP ${response.status}).`);
    }

    let data: unknown;
    try {
      data = await response.json();
    } catch {
      throw new Error('Resposta inválida do servidor do placar.');
    }

    const entries =
      typeof data === 'object' && data !== null && Array.isArray((data as Record<string, unknown>).entries)
        ? ((data as Record<string, unknown>).entries as unknown[])
        : null;
    if (!entries) {
      throw new Error('Resposta inválida do servidor do placar.');
    }

    return entries.filter(isScoreEntry);
  }

  async submit(entry: NewScore): Promise<void> {
    let response: Response;
    try {
      response = await this.fetchImpl(this.endpoint, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
        },
        body: JSON.stringify({
          nickname: entry.nickname,
          score: entry.score,
          mode: entry.mode,
        }),
      });
    } catch {
      throw new Error('Não foi possível conectar ao servidor do placar.');
    }

    if (!response.ok) {
      const serverMessage = await readErrorMessage(response);
      throw new Error(serverMessage ?? `Não foi possível salvar no placar online (HTTP ${response.status}).`);
    }
  }
}
