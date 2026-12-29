import { useState } from 'react';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { FileText, HelpCircle, ExternalLink, Mail, MessageSquare } from 'lucide-react';
import { STATUS_API } from '@/api/http-source';
import { useLanguage } from '@/context/language-context';
import { versionCommitUrl } from '@/lib/version';

/** Where this install's status API lives, as a full URL (VITE_STATUS_API or /status on this origin). */
function statusApiBase(): string {
  try {
    return new URL(STATUS_API, window.location.origin).href.replace(/\/$/, '');
  } catch {
    return STATUS_API;
  }
}

export function Footer({
  version,
  isAdmin = false,
  privacy = false,
}: {
  version: string;
  /** Only an administrator can open the page the documentation leads to. */
  isAdmin?: boolean;
  /** There is a privacy page to link (session.privacy). */
  privacy?: boolean;
}) {
  const { t } = useLanguage();
  const statusBase = statusApiBase();
  const [showDocsModal, setShowDocsModal] = useState(false);
  const [showSupportModal, setShowSupportModal] = useState(false);

  return (
    <>
      <footer className="text-muted-foreground flex flex-wrap items-center gap-x-6 gap-y-2 border-t border-border px-6 py-3 text-xs print:hidden max-sm:gap-y-0">
        {/* The version links to the exact commit on GitHub - one click from a
            running install tells precisely what is deployed. */}
        <a
          href={versionCommitUrl(version)}
          target="_blank"
          rel="noreferrer"
          // 40 px lines on a phone. The two buttons wrap under this link, so
          // a tap area would reach from one line into the other.
          className="hover:text-foreground transition-colors underline decoration-dotted underline-offset-2 max-sm:inline-flex max-sm:min-h-10 max-sm:items-center"
          title={t('footer.version_link_title', 'Otevřít zdrojový kód této verze na GitHubu')}
        >
          Blood Kings Monitoring v{version}
        </a>

        <div className="ml-auto flex flex-wrap items-center gap-x-6 gap-y-2">
          {/* The API status moved to the sidebar's server card (layout/
              server-status-card), which refreshes it every minute. */}
          <button
            type="button"
            onClick={() => setShowDocsModal(true)}
            className="hover:text-foreground transition-colors cursor-pointer bg-transparent border-0 p-0 text-xs text-muted-foreground underline max-sm:min-h-10"
          >
            {t('footer.docs', 'Dokumentace')}
          </button>

          <button
            type="button"
            onClick={() => setShowSupportModal(true)}
            className="hover:text-foreground transition-colors cursor-pointer bg-transparent border-0 p-0 text-xs text-muted-foreground underline max-sm:min-h-10"
          >
            {t('footer.support', 'Podpora a kontakt')}
          </button>

          {privacy && (
            <Link
              to="/privacy"
              className="hover:text-foreground inline-flex items-center underline transition-colors max-sm:min-h-10"
            >
              {t('privacy.title', 'Ochrana soukromí')}
            </Link>
          )}
        </div>
      </footer>

      {/* Both modals were hand-rolled cards painted slate in both themes: a
          near-black box over a white page, no focus trap and no Escape. The
          Dialog primitive gives them the page's own surface and the keyboard. */}
      <Dialog open={showDocsModal} onOpenChange={setShowDocsModal}>
        <DialogContent holdsInput={false} className="max-h-[85dvh] max-w-2xl">
          <DialogHeader className="flex-row items-center gap-3 border-b border-border">
            <FileText aria-hidden="true" className="size-6 shrink-0 text-primary" />
            <div>
              <DialogTitle>{t('footer.docs_title', 'Dokumentace a nápověda')}</DialogTitle>
              <DialogDescription className="text-xs">
                {t('footer.docs_subtitle', 'Příručka k monitorování, API a instalačním agentům.')}
              </DialogDescription>
            </div>
          </DialogHeader>

          <div className="text-muted-foreground space-y-4 px-5 py-4 text-xs">
            <section className="space-y-1.5">
              <h4 className="text-foreground text-sm font-semibold">
                {t('footer.docs_section1_title', '1. Monitoring HTTP a SSL webů')}
              </h4>
              <p className="leading-relaxed">
                {t(
                  'footer.docs_section1_desc',
                  'Systém pravidelně v 60s intervalu testuje dostupnost vašich webů, vyhodnocuje latenci odpovědi, HTTP stavové kódy a platnost SSL/TLS certifikátů.'
                )}
              </p>
            </section>

            <section className="space-y-1.5">
              <h4 className="text-foreground text-sm font-semibold">
                {t('footer.docs_section2_title', '2. Instalace systémového agenta')}
              </h4>
              <p className="leading-relaxed">
                {t(
                  'footer.docs_section2_desc_prefix',
                  'Pro měření CPU, RAM a zaplnění diskových oddílů na Linux/OpenWrt serverech použijte jednorázový instalační skript v sekci'
                )}{' '}
                {isAdmin ? (
                  <a href="/app/api-agents" className="text-link underline">
                    {t('nav.api-agents', 'API a agenti')}
                  </a>
                ) : (
                  `${t('nav.api-agents', 'API a agenti')} (${t('footer.docs_admins', 'jen pro správce')})`
                )}
                .
              </p>
            </section>

            <section className="space-y-1.5">
              <h4 className="text-foreground text-sm font-semibold">
                {t('footer.docs_section3_title', '3. Veřejné API a exportér pro Prometheus')}
              </h4>
              {/* This install's own address: the author's domain was written
                  here, so a self-hoster read the API of somebody else's server. */}
              <p className="bg-muted rounded border border-border p-2 font-mono text-2xs leading-relaxed">
                GET {statusBase}/api.php?action=public_status
                <br />
                GET {statusBase}/metrics.php (Prometheus format)
              </p>
            </section>
          </div>

          <DialogFooter>
            <Button size="sm" onClick={() => setShowDocsModal(false)}>
              {t('footer.close_docs', 'Zavřít dokumentaci')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={showSupportModal} onOpenChange={setShowSupportModal}>
        <DialogContent holdsInput={false} className="max-w-md">
          <DialogHeader className="flex-row items-center gap-3 border-b border-border">
            <HelpCircle aria-hidden="true" className="size-6 shrink-0 text-primary" />
            <div>
              <DialogTitle>{t('footer.support', 'Podpora a kontakt')}</DialogTitle>
              <DialogDescription className="text-xs">
                {t('footer.support_subtitle', 'Podpora pro monitorovací systém Blood Kings.')}
              </DialogDescription>
            </div>
          </DialogHeader>

          <div className="space-y-3 px-5 py-4 text-xs">
            <div className="bg-muted flex items-center gap-3 rounded-lg border border-border p-3">
              <Mail aria-hidden="true" className="size-5 shrink-0 text-primary" />
              <div>
                <p className="font-semibold">{t('footer.email_support', 'E-mailová podpora')}</p>
                <p className="text-muted-foreground font-mono text-2xs">support@bloodkings.eu</p>
              </div>
            </div>

            <div className="bg-muted flex items-center gap-3 rounded-lg border border-border p-3">
              <MessageSquare aria-hidden="true" className="size-5 shrink-0 text-primary" />
              <div>
                <p className="font-semibold">{t('footer.discord_community', 'Komunita a bot na Discordu')}</p>
                <a
                  href="https://discord.gg/2bcsnte"
                  target="_blank"
                  rel="noreferrer"
                  className="text-link inline-flex items-center gap-1 font-mono text-2xs hover:underline"
                >
                  {t('footer.join_discord', 'Připojit se k Discordu')} <ExternalLink className="size-3" />
                </a>
              </div>
            </div>
          </div>

          <DialogFooter>
            <Button size="sm" onClick={() => setShowSupportModal(false)}>
              {t('common.close', 'Zavřít')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}
