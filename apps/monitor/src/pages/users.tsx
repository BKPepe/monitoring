import * as React from 'react';
import { KeyRound, Pencil, Plus, Trash2, UserPlus, Users } from 'lucide-react';
import { Panel } from '@/components/ui/panel';
import { Pill } from '@/components/ui/pill';
import { PageHeader } from '@/components/layout/page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { appApi, ApiError, type ApiMonitor, type ApiUser } from '@/api/app-api';
import { useSession } from '@/api/use-session';
import { useLanguage } from '@/context/language-context';
import { resolveUrl } from '@/api/http-source';
import { UserAuditLog } from '@/components/user-audit-log';
import { monitorAddress } from '@/lib/monitor-type';
import { LoadingState, EmptyState, ErrorState } from '@/components/ui/states';

export function UsersPage() {
  const { t } = useLanguage();
  const { session, loading: sessionLoading, isAdmin } = useSession();
  const [users, setUsers] = React.useState<ApiUser[] | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [editing, setEditing] = React.useState<ApiUser | 'new' | null>(null);
  const [deleting, setDeleting] = React.useState<ApiUser | null>(null);
  const [notice, setNotice] = React.useState<string | null>(null);

  const reload = React.useCallback(() => {
    appApi
      .getUsers()
      .then((list) => {
        setUsers(list);
        setError(null);
      })
      .catch((err: unknown) =>
        setError(err instanceof Error ? err.message : t('users.load_error', 'Načtení uživatelů selhalo'))
      );
  }, [t]);

  React.useEffect(() => {
    if (isAdmin) reload();
  }, [isAdmin, reload]);

  if (sessionLoading) {
    return <LoadingState label={t('common.loading', 'Načítám…')} size="page" />;
  }

  if (!session?.authenticated) return <LoginRequired loginUrl={session?.loginUrl ?? '/app/setup'} />;
  if (!isAdmin) return <AdminRequired />;

  return (
    <div className="flex flex-col gap-6">
      <PageHeader
        title={t('nav.users', 'Uživatelé')}
        subtitle={t('users.subtitle', 'Účty, role a přístup do administrace.')}
        actions={
          <Button variant="primary" size="sm" onClick={() => setEditing('new')}>
            <UserPlus />
            {t('users.add_user', 'Nový uživatel')}
          </Button>
        }
      />

      {notice && <div className="border-up/30 bg-up/12 text-up rounded-lg border px-3 py-2 text-sm">{notice}</div>}
      {error && users !== null && <ErrorState message={error} onRetry={reload} />}

      <Panel
        icon={Users}
        title={t('users.account_list', 'Seznam účtů')}
        count={users?.length}
        padding="none"
        bodyClassName="pb-1"
      >
        {users === null ? (
          error ? (
            <ErrorState message={error} onRetry={reload} className="mx-4 mb-4" />
          ) : (
            <LoadingState label={t('common.loading', 'Načítám…')} />
          )
        ) : users.length === 0 ? (
          <EmptyState title={t('users.none', 'Žádní uživatelé.')} />
        ) : (
          <>
            {/* Mobil: karty misto tabulky - ctyri sloupce s akcemi se na
                  uzkem displeji nedaji obsluhovat. */}
            <div className="flex flex-col gap-2 px-4 pb-4 md:hidden">
              {users.map((user) => (
                <div key={user.id} className="bg-inset rounded-lg border border-border p-3">
                  <div className="flex items-start justify-between gap-2">
                    <Avatar name={user.username} />
                    <div className="min-w-0 flex-1 leading-tight">
                      <p className="truncate text-sm font-semibold">
                        {user.username}
                        {user.isSelf && (
                          <span className="text-muted-foreground ml-2 text-xs">{t('users.you_suffix', '(vy)')}</span>
                        )}
                      </p>
                      <p className="text-muted-foreground truncate text-xs">{user.email}</p>
                    </div>
                    <Pill tone={user.role === 'admin' ? 'primary' : 'neutral'}>
                      {user.role === 'admin'
                        ? t('users.role_admin', 'Administrátor')
                        : t('users.role_user', 'Uživatel')}
                    </Pill>
                  </div>

                  <div className="mt-2 flex flex-wrap items-center gap-1.5">
                    {user.totpEnabled && (
                      <Pill tone="up" size="sm" srLabel={t('users.totp_sr', 'Dvoufázové ověření zapnuto')}>
                        2FA
                      </Pill>
                    )}
                    {user.oauthProvider && (
                      <Pill tone="info" size="sm">
                        <KeyRound aria-hidden="true" className="size-3" />
                        {user.oauthProvider}
                      </Pill>
                    )}
                    {!user.totpEnabled && !user.oauthProvider && (
                      <span className="text-muted-foreground text-xs">{t('users.password_only', 'jen heslo')}</span>
                    )}
                    <div className="ml-auto flex gap-1">
                      <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => setEditing(user)}
                        aria-label={t('users.edit_aria', { name: user.username }, `Upravit ${user.username}`)}
                      >
                        <Pencil />
                      </Button>
                      <Button
                        variant="ghost"
                        size="sm"
                        disabled={user.isSelf}
                        onClick={() => setDeleting(user)}
                        aria-label={t('users.delete_aria', { name: user.username }, `Smazat ${user.username}`)}
                      >
                        <Trash2 />
                      </Button>
                    </div>
                  </div>
                </div>
              ))}
            </div>

            <div className="hidden md:block">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead className="pl-5">{t('users.col_user', 'Uživatel')}</TableHead>
                    <TableHead>{t('users.field_role', 'Role')}</TableHead>
                    <TableHead>{t('users.col_security', 'Zabezpečení')}</TableHead>
                    <TableHead className="pr-5 text-right">{t('common.actions', 'Akce')}</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {users.map((user) => (
                    <TableRow key={user.id}>
                      <TableCell className="pl-5">
                        <div className="flex items-center gap-3 leading-tight">
                          <Avatar name={user.username} />
                          <div className="min-w-0">
                            <p className="font-medium">
                              {user.username}
                              {user.isSelf && (
                                <span className="text-muted-foreground ml-2 text-xs">
                                  {t('users.you_suffix', '(vy)')}
                                </span>
                              )}
                            </p>
                            <p className="text-muted-foreground text-xs">{user.email}</p>
                          </div>
                        </div>
                      </TableCell>
                      <TableCell>
                        <Pill tone={user.role === 'admin' ? 'primary' : 'neutral'}>
                          {user.role === 'admin'
                            ? t('users.role_admin', 'Administrátor')
                            : t('users.role_user', 'Uživatel')}
                        </Pill>
                      </TableCell>
                      <TableCell>
                        <div className="flex flex-wrap items-center gap-1.5">
                          {user.totpEnabled && (
                            <Pill tone="up" size="sm" srLabel={t('users.totp_sr', 'Dvoufázové ověření zapnuto')}>
                              2FA
                            </Pill>
                          )}
                          {user.oauthProvider && (
                            <Pill tone="info" size="sm">
                              <KeyRound aria-hidden="true" className="size-3" />
                              {user.oauthProvider}
                            </Pill>
                          )}
                          {!user.totpEnabled && !user.oauthProvider && (
                            <span className="text-muted-foreground text-xs">
                              {t('users.password_only', 'jen heslo')}
                            </span>
                          )}
                        </div>
                      </TableCell>
                      <TableCell className="pr-5">
                        <div className="flex justify-end gap-1">
                          <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => setEditing(user)}
                            aria-label={t('users.edit_aria', { name: user.username }, `Upravit ${user.username}`)}
                          >
                            <Pencil />
                          </Button>
                          <Button
                            variant="ghost"
                            size="sm"
                            // A self-account cannot be deleted - the server rejects it
                            // anyway, this button just signals that upfront.
                            disabled={user.isSelf}
                            onClick={() => setDeleting(user)}
                            aria-label={t('users.delete_aria', { name: user.username }, `Smazat ${user.username}`)}
                          >
                            <Trash2 />
                          </Button>
                        </div>
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          </>
        )}
      </Panel>

      {editing && (
        <UserDialog
          user={editing === 'new' ? null : editing}
          onClose={() => setEditing(null)}
          onSaved={(message) => {
            setEditing(null);
            setNotice(message);
            reload();
          }}
        />
      )}

      {deleting && (
        <DeleteDialog
          user={deleting}
          onClose={() => setDeleting(null)}
          onDeleted={() => {
            setNotice(
              t('users.deleted_notice', { name: deleting.username }, `Uživatel ${deleting.username} byl smazán.`)
            );
            setDeleting(null);
            reload();
          }}
        />
      )}

      {/* System Audit Log */}
      {/* The account audit trail only. The monitor check log that sat here as
          an "audit log" (it read monitor_logs) lives in Protokol kontrol (W2-6). */}
      <UserAuditLog />
    </div>
  );
}

function UserDialog({
  user,
  onClose,
  onSaved,
}: {
  user: ApiUser | null;
  onClose: () => void;
  onSaved: (message: string) => void;
}) {
  const { t } = useLanguage();
  const [username, setUsername] = React.useState(user?.username ?? '');
  const [email, setEmail] = React.useState(user?.email ?? '');
  const [phone, setPhone] = React.useState(user?.phone ?? '');
  const [role, setRole] = React.useState(user?.role ?? 'user');
  const [monitorIds, setMonitorIds] = React.useState<number[]>(user?.monitorIds ?? []);
  const [password, setPassword] = React.useState('');
  const [saving, setSaving] = React.useState(false);
  const [formError, setFormError] = React.useState<string | null>(null);

  async function submit(event: React.FormEvent) {
    event.preventDefault();
    setSaving(true);
    setFormError(null);

    try {
      const result = await appApi.saveUser({
        id: user?.id,
        username,
        email,
        phone,
        role,
        password: password || undefined,
        // An admin sees every monitor; the assignment only matters for a user.
        // Sent for a user even when empty, so unticking everything really removes access.
        monitorIds: role === 'user' ? monitorIds : undefined,
      });

      if (user) {
        onSaved(t('users.save_updated', { name: username }, `Uživatel ${username} byl upraven.`));
      } else if (result.invited) {
        onSaved(
          t(
            'users.save_invited',
            { name: username, email },
            `Účet ${username} byl vytvořen, pozvánka odeslána na ${email}.`
          )
        );
      } else if (password) {
        onSaved(t('users.save_created', { name: username }, `Účet ${username} byl vytvořen.`));
      } else {
        // Account was created but the email failed to send - the admin needs
        // to know, otherwise the user will wait for an invite that never arrives.
        onSaved(
          t(
            'users.save_created_no_invite',
            { name: username },
            `Účet ${username} byl vytvořen, ale pozvánku se nepodařilo odeslat.`
          )
        );
      }
    } catch (err) {
      setFormError(err instanceof ApiError ? err.message : t('users.save_failed', 'Uložení selhalo.'));
    } finally {
      setSaving(false);
    }
  }

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent holdsInput>
        <form onSubmit={submit}>
          <DialogHeader>
            <DialogTitle>
              {user
                ? t('users.edit_aria', { name: user.username }, `Upravit ${user.username}`)
                : t('users.add_user', 'Nový uživatel')}
            </DialogTitle>
            <DialogDescription>
              {user
                ? t('users.edit_desc', 'Heslo nechte prázdné, pokud ho nechcete měnit.')
                : t('users.new_desc', 'Bez hesla se odešle pozvánka s odkazem na jeho nastavení.')}
            </DialogDescription>
          </DialogHeader>

          <div className="flex flex-col gap-3 px-5 pb-4">
            <Field label={t('users.field_username', 'Uživatelské jméno')} required>
              <Input value={username} onChange={(e) => setUsername(e.target.value)} required />
            </Field>
            <Field label={t('users.field_email', 'E-mail')} required>
              <Input type="email" value={email} onChange={(e) => setEmail(e.target.value)} required />
            </Field>
            <Field label={t('users.field_phone', 'Telefon')}>
              <Input value={phone} onChange={(e) => setPhone(e.target.value)} />
            </Field>
            <Field label={t('users.field_role', 'Role')}>
              <select
                value={role}
                onChange={(e) => setRole(e.target.value)}
                className="bg-secondary/60 h-9 w-full rounded-md border border-input px-3 text-sm max-sm:h-11 max-sm:text-base"
              >
                <option value="user">{t('users.role_user', 'Uživatel')}</option>
                <option value="admin">{t('users.role_admin', 'Administrátor')}</option>
              </select>
            </Field>
            <MonitorAccessField role={role} value={monitorIds} onChange={setMonitorIds} />
            <Field label={user ? t('users.field_new_password', 'Nové heslo') : t('users.field_password', 'Heslo')}>
              <Input
                type="password"
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                minLength={8}
                autoComplete="new-password"
                placeholder={
                  user
                    ? t('users.password_unchanged', 'Beze změny')
                    : t('users.password_invite', 'Prázdné = poslat pozvánku')
                }
              />
            </Field>

            {formError && <p className="text-down text-sm">{formError}</p>}
          </div>

          <DialogFooter>
            <Button type="button" variant="ghost" size="sm" onClick={onClose}>
              {t('common.cancel', 'Zrušit')}
            </Button>
            <Button type="submit" variant="primary" size="sm" disabled={saving}>
              <Plus />
              {saving ? t('common.saving', 'Ukládám…') : t('users.save_btn', 'Uložit')}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

function DeleteDialog({ user, onClose, onDeleted }: { user: ApiUser; onClose: () => void; onDeleted: () => void }) {
  const { t } = useLanguage();
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  async function confirm() {
    setBusy(true);
    setError(null);
    try {
      await appApi.deleteUser(user.id);
      onDeleted();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : t('users.delete_failed', 'Smazání selhalo.'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent holdsInput={false} className="max-w-md">
        <DialogHeader>
          <DialogTitle>{t('users.delete_confirm_title', 'Smazat uživatele?')}</DialogTitle>
          <DialogDescription>
            {t('users.delete_confirm_prefix', 'Účet')} <strong>{user.username}</strong> ({user.email}){' '}
            {t('users.delete_confirm_suffix', 'bude nenávratně odstraněn.')}
          </DialogDescription>
        </DialogHeader>

        {error && <p className="text-down px-5 pb-2 text-sm">{error}</p>}

        <DialogFooter>
          <Button variant="ghost" size="sm" onClick={onClose}>
            {t('common.cancel', 'Zrušit')}
          </Button>
          <Button variant="destructive" size="sm" onClick={confirm} disabled={busy}>
            <Trash2 />
            {busy ? t('users.deleting', 'Mažu…') : t('common.delete', 'Smazat')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/**
 * Which monitors a user may see. A monitor can belong to several users, and a
 * user sees nothing else in the app - not in lists, charts, reports or alerts.
 * Grouped by device, because a router or a server usually carries several
 * monitors and handing out half of a device is rarely what the admin means.
 */
function MonitorAccessField({
  role,
  value,
  onChange,
}: {
  role: string;
  value: number[];
  onChange: (ids: number[]) => void;
}) {
  const { t } = useLanguage();
  const [monitors, setMonitors] = React.useState<ApiMonitor[] | null>(null);
  const [loadError, setLoadError] = React.useState(false);

  const load = React.useCallback(() => {
    setLoadError(false);
    appApi
      .getMonitors()
      .then(setMonitors)
      .catch(() => setLoadError(true));
  }, []);
  React.useEffect(load, [load]);

  if (role === 'admin') {
    return (
      <Field label={t('users.field_monitors', 'Přístup k monitorům')}>
        <p className="text-muted-foreground text-xs">
          {t('users.monitors_admin', 'Administrátor vidí všechny monitory.')}
        </p>
      </Field>
    );
  }

  const selected = new Set(value);
  const ticked = (monitors ?? []).filter((m) => selected.has(m.id)).length;
  // One row per monitor with its target. Two monitors can share a name, and a
  // checkbox over a shared name used to grant both.
  const sorted = [...(monitors ?? [])].sort((a, b) => a.name.localeCompare(b.name, 'cs') || a.id - b.id);
  const toggle = (id: number, on: boolean) => {
    const next = new Set(selected);
    if (on) next.add(id);
    else next.delete(id);
    onChange([...next].sort((a, b) => a - b));
  };

  return (
    // min-w-0: a fieldset is as wide as its widest content by default, so
    // one long monitor address pushed the whole dialog past a phone's edge.
    <fieldset className="flex min-w-0 flex-col gap-1.5">
      <legend className="text-muted-foreground mb-1.5 text-xs font-medium">
        {t('users.field_monitors', 'Přístup k monitorům')}
        {/* What is ticked below. Access to an archived monitor is kept, and nobody sees that one meanwhile. */}
        {monitors && (
          <span className="ml-1.5 tabular-nums">
            {t('users.monitors_count', { count: ticked }, `${ticked} přiřazeno`)}
          </span>
        )}
      </legend>
      <p className="text-muted-foreground text-xs">
        {t(
          'users.monitors_hint',
          'Uživatel uvidí jen zaškrtnuté monitory a jen je může sledovat. Měnit je může dál jen administrátor. Zapnout pronajatý server mu můžete povolit v úpravě monitoru, v části Panel hostingu.'
        )}
      </p>
      {loadError ? (
        <ErrorState message={t('users.monitors_load_error', 'Seznam monitorů se nepodařilo načíst.')} onRetry={load} />
      ) : monitors === null ? (
        <LoadingState size="inline" label={t('dashboard.loading_monitors', 'Načítám monitory…')} />
      ) : monitors.length === 0 ? (
        <p className="text-muted-foreground text-xs">{t('users.monitors_none', 'Zatím tu nejsou žádné monitory.')}</p>
      ) : (
        <div className="max-h-56 space-y-1 overflow-y-auto rounded-md border border-border p-2" tabIndex={0}>
          {sorted.map((m) => (
            <label key={m.id} className="flex min-w-0 items-center gap-2 text-sm">
              <input type="checkbox" checked={selected.has(m.id)} onChange={(e) => toggle(m.id, e.target.checked)} />
              <span className="min-w-0 truncate">{m.name}</span>
              <span className="text-muted-foreground text-2xs shrink-0">{m.type}</span>
              <span className="text-muted-foreground min-w-0 truncate font-mono text-2xs">{monitorAddress(m)}</span>
            </label>
          ))}
        </div>
      )}
    </fieldset>
  );
}

function Field({ label, required, children }: { label: string; required?: boolean; children: React.ReactNode }) {
  return (
    <label className="flex flex-col gap-1.5">
      <span className="text-muted-foreground text-xs font-medium">
        {label}
        {required && <span className="text-down ml-0.5">*</span>}
      </span>
      {children}
    </label>
  );
}

function LoginRequired({ loginUrl }: { loginUrl: string }) {
  const { t } = useLanguage();
  return (
    <Panel bodyClassName="grid place-items-center gap-3 py-12 text-center">
      <div>
        <p className="font-medium">{t('common.login_required', 'Přihlášení vyžadováno')}</p>
        <p className="text-muted-foreground text-sm">
          {t('users.login_required_desc', 'Správa uživatelů je dostupná jen přihlášeným administrátorům.')}
        </p>
      </div>
      <Button variant="primary" size="sm" asChild>
        <a href={resolveUrl(loginUrl)}>{t('settings.go_to_login', 'Přejít na přihlášení')}</a>
      </Button>
    </Panel>
  );
}

function AdminRequired() {
  const { t } = useLanguage();
  return (
    <Panel bodyClassName="grid place-items-center gap-2 py-12 text-center">
      <p className="font-medium">{t('common.no_permission', 'Nedostatečná oprávnění')}</p>
      <p className="text-muted-foreground text-sm">
        {t('users.insufficient_perms_desc', 'Správu uživatelů může otevřít jen administrátor.')}
      </p>
    </Panel>
  );
}

/** The initial in a circle (NetPulse "My profile"): decoration, the name is written next to it. */
function Avatar({ name }: { name: string }) {
  return (
    <span
      aria-hidden="true"
      className="bg-primary/12 text-link grid size-9 shrink-0 place-items-center rounded-full text-sm font-semibold uppercase"
    >
      {name.slice(0, 1)}
    </span>
  );
}
