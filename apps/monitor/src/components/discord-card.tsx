import { LastKnownNote } from '@/components/last-known-note';
import { StatBlock } from '@/components/stat-block';
import { MessageSquare, Volume2, Users, ExternalLink } from 'lucide-react';
import { useLanguage } from '@/context/language-context';

interface DiscordMember {
  username: string;
  status?: string | null;
  game?: string | null;
}

interface DiscordVoiceChannel {
  name?: string | null;
  /** The names of who is in the channel, as check_discord collects them. */
  users?: string[] | null;
}

/**
 * Detail Discord serveru z widget API.
 *
 * The data (server name, online count, voice channels, member list) was
 * collected every minute, but except the online count nothing showed anywhere.
 *
 * The widget API has two limitations stated here out loud instead of pretending:
 * it returns only members currently online (not the whole list), and at most 100
 * of them - which is why "total members" is written nowhere.
 */
export function DiscordCard({ d, status, since }: { d: Record<string, any>; status?: string; since?: string | null }) {
  const { t } = useLanguage();

  const members: DiscordMember[] = Array.isArray(d.members) ? d.members : [];
  const voice: DiscordVoiceChannel[] = Array.isArray(d.voice_channels) ? d.voice_channels : [];
  const presence = typeof d.presence_count === 'number' ? d.presence_count : null;

  // Bots cannot be told from humans via the widget API, so no such claim is made.
  // The breakdown comes from the server, over every member the widget listed:
  // counted here from the 15 the details keep, it sat next to the whole
  // online count (R301). Without it, nothing is counted.
  const byStatus: Record<string, number> =
    d.members_by_status && typeof d.members_by_status === 'object' && !Array.isArray(d.members_by_status)
      ? Object.fromEntries(
          Object.entries(d.members_by_status as Record<string, unknown>).filter(
            (e): e is [string, number] => typeof e[1] === 'number'
          )
        )
      : {};
  const listed = typeof d.members_listed === 'number' ? d.members_listed : null;

  const statusLabel: Record<string, string> = {
    online: t('common.online', 'Online'),
    idle: t('discord.status_idle', 'Nepřítomen'),
    dnd: t('discord.status_dnd', 'Nerušit'),
    offline: t('common.offline', 'Offline'),
    unknown: t('common.unknown', 'Neznámý'),
  };

  const statusDot: Record<string, string> = {
    online: 'bg-up',
    idle: 'bg-warning',
    dnd: 'bg-down',
    offline: 'bg-muted-foreground',
    unknown: 'bg-muted-foreground',
  };

  return (
    <div data-slot="well" className="bg-inset rounded-xl border border-border space-y-4 p-5">
      <div className="flex items-center gap-3 border-b border-border pb-3">
        <MessageSquare className="size-5" style={{ color: '#5865F2' }} />
        <div className="min-w-0">
          <h3 className="text-sm font-semibold">{d.name || t('montype.discord', 'Discord server')}</h3>
          <p className="text-muted-foreground text-xs">
            {status === undefined || status === 'up' || status === 'warning'
              ? t('discord.subtitle', 'Živý stav ze serverového widgetu.')
              : t('discord.subtitle_stale', 'Stav ze serverového widgetu.')}
          </p>
          {/* A server that has not answered once has no last known figures. */}
          {(presence !== null || Boolean(d.name)) && <LastKnownNote status={status} at={since} />}
        </div>
        {d.instant_invite && (
          <a
            href={d.instant_invite}
            target="_blank"
            rel="noreferrer"
            className="text-link ml-auto inline-flex shrink-0 items-center gap-1 text-xs font-semibold hover:underline"
          >
            {t('discord.invite', 'Pozvánka')} <ExternalLink className="size-3" />
          </a>
        )}
      </div>

      <div className="grid gap-3 sm:grid-cols-2">
        {/* Online -------------------------------------------------------- */}
        <StatBlock icon={Users} label={t('discord.presence', 'Právě online')} value={presence}>
          {presence == null && (
            <p className="text-muted-foreground text-2xs">
              {t('discord.presence_unknown', 'Widget zatím neodpověděl')}
            </p>
          )}
          {Object.keys(byStatus).length > 0 && (
            <div className="text-muted-foreground mt-2 flex flex-wrap gap-x-3 gap-y-0.5 text-2xs">
              {Object.entries(byStatus).map(([key, count]) => (
                <span key={key} className="inline-flex items-center gap-1">
                  <span className={`size-1.5 rounded-full ${statusDot[key] ?? statusDot.unknown}`} />
                  {statusLabel[key] ?? key}: {count}
                </span>
              ))}
              {/* The widget lists at most 100: the breakdown may cover fewer than are online. */}
              {listed !== null && presence !== null && listed < presence && (
                <span>{t('discord.by_status_of', { n: listed }, `z ${listed} vypsaných`)}</span>
              )}
            </div>
          )}
        </StatBlock>

        {/* Voice channels ------------------------------------------------ */}
        <StatBlock icon={Volume2} label={t('discord.voice', 'Hlasové kanály')}>
          {voice.length === 0 ? (
            <p className="text-muted-foreground mt-1 text-sm">{t('discord.voice_empty', 'Nikdo v hlasovém kanálu')}</p>
          ) : (
            <ul className="mt-1.5 space-y-1">
              {voice.map((ch, i) => (
                <li key={`${ch.name ?? 'ch'}-${i}`} className="flex items-center justify-between gap-2 text-xs">
                  <span className="min-w-0 truncate font-medium">{ch.name ?? '—'}</span>
                  <span className="text-muted-foreground shrink-0" title={ch.users?.join(', ')}>
                    {ch.users == null
                      ? '—'
                      : t('discord.voice_users', { count: ch.users.length }, `${ch.users.length} uživatelů`)}
                  </span>
                </li>
              ))}
            </ul>
          )}
        </StatBlock>
      </div>

      {/* Members online ---------------------------------------------------- */}
      {members.length > 0 && (
        <div>
          <p className="text-muted-foreground mb-1.5 text-xs font-medium">{t('discord.members', 'Členové online')}</p>
          <div className="flex flex-wrap gap-1.5">
            {members.map((m, i) => (
              <span
                key={`${m.username}-${i}`}
                className="bg-secondary/50 inline-flex items-center gap-1.5 rounded-md px-2 py-1 text-xs"
                title={m.game ? t('discord.playing', { game: m.game }, `Hraje ${m.game}`) : undefined}
              >
                <span
                  className={`size-1.5 rounded-full ${statusDot[(m.status ?? 'unknown').toLowerCase()] ?? statusDot.unknown}`}
                />
                <span className="max-w-32 truncate">{m.username}</span>
                {m.game && <span className="text-muted-foreground max-w-24 truncate">· {m.game}</span>}
              </span>
            ))}
          </div>
          <p className="text-muted-foreground mt-2 text-2xs leading-relaxed">
            {t(
              'discord.members_note',
              'Widget vrací jen právě připojené členy (nejvýš 100), ne celý seznam serveru — počet členů celkem odsud zjistit nelze.'
            )}
          </p>
        </div>
      )}
    </div>
  );
}
