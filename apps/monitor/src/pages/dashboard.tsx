import * as React from 'react';
import { Link } from 'react-router';
import { ChartLine, LayoutGrid, Plus, Radar, Router as RouterIcon } from 'lucide-react';
import { useSession } from '@/api/use-session';
import { FilterPills } from '@/components/filter-pills';
import { Button } from '@/components/ui/button';
import { Panel } from '@/components/ui/panel';
import { EmptyState, LoadingState } from '@/components/ui/states';
import { DataSourceBanner } from '@/components/data-source-banner';
import { CollectorHealthBanner } from '@/components/collector-health-banner';
import { NotificationHealthBanner } from '@/components/notification-health-banner';
import { SiteHealthBanner } from '@/components/site-health-banner';
import { CollectionIssuesBanner } from '@/components/collection-issues-banner';
import { useLanguage } from '@/context/language-context';
import { useDashboardView } from '@/lib/dashboard-view';
import { useDashboardData } from './dashboard-data';
import { DashboardOverview } from './dashboard-overview';

// The panels bring the health score, the device cards and the layout editor,
// and the summary is what opens: they load for those who chose them.
const DashboardPanels = React.lazy(() => import('./dashboard-panels').then((m) => ({ default: m.DashboardPanels })));

export function DashboardPage() {
  const { t } = useLanguage();
  const { isAdmin } = useSession();
  const [view, chooseView] = useDashboardView();
  const data = useDashboardData();
  const { monitorsData, monitors, monitorsError } = data;
  // A fleet that answered with nothing in it: the first run, not an all-clear (conv-12).
  const emptyFleet = monitorsData !== null && monitorsData.length === 0 && monitorsError === null;

  return (
    <div className="flex flex-col gap-6">
      <DataSourceBanner />

      {/* Louder than any single monitor: when cron stops, every number below is
          stale and the page would otherwise look calm. */}
      <CollectorHealthBanner />

      {/* The site's own faults nothing else reports, e.g. a hand-edited
          config.php that prints bytes. Admin only. */}
      <SiteHealthBanner />

      {/* Just as loud: an alert that no longer reaches anybody is an outage
          nobody hears about. Admin only. */}
      <NotificationHealthBanner />

      <CollectionIssuesBanner monitors={monitors} />

      <div className="flex flex-wrap items-center gap-x-4 gap-y-3">
        {/* The page's one heading: a screen reader's heading list starts here (kit rule 1). */}
        <h1 className="text-xl font-semibold tracking-tight max-sm:w-full sm:mr-auto sm:text-2xl">
          {view === 'panels' ? t('overview.panels', 'Vlastní panely') : t('dashboard.title', 'Přehled služeb')}
        </h1>
        {!emptyFleet && (
          <>
            {/* On the panels neither is pressed, and either one leads back. */}
            <FilterPills
              label={t('overview.view', 'Zobrazení')}
              className="pointer-coarse:[&_button]:min-h-11"
              value={view}
              onChange={chooseView}
              options={[
                { value: 'summary', label: t('overview.view_summary', 'Souhrn'), icon: LayoutGrid },
                { value: 'metrics', label: t('overview.view_metrics', 'Metriky'), icon: ChartLine },
              ]}
            />
            {isAdmin && (
              <Button asChild variant="primary" className="max-sm:ml-auto max-sm:size-11 max-sm:px-0">
                <Link to="/infrastructure?add=1">
                  <Plus aria-hidden="true" />
                  <span className="max-sm:sr-only">{t('overview.add', 'Přidat monitor')}</span>
                </Link>
              </Button>
            )}
          </>
        )}
      </div>

      {emptyFleet ? (
        <FirstRunCard isAdmin={isAdmin} />
      ) : view === 'panels' ? (
        <React.Suspense fallback={<LoadingState size="page" label={t('overview.panels_loading', 'Načítám panely…')} />}>
          <DashboardPanels data={data} />
        </React.Suspense>
      ) : (
        <DashboardOverview data={data} view={view} onView={chooseView} />
      )}
    </div>
  );
}

/**
 * A fresh install (conv-12). With nothing to watch, the dashboard used to
 * say "Nic nevyžaduje pozornost" in green - an all-clear about nothing. The
 * first screen now says what to do next. An account nobody gave a monitor to
 * cannot add one, it reads who decides.
 */
function FirstRunCard({ isAdmin }: { isAdmin: boolean }) {
  const { t } = useLanguage();
  if (!isAdmin) {
    return (
      <Panel data-testid="dashboard-first-run" bodyClassName="py-10">
        <EmptyState
          icon={<Radar />}
          title={t('infra.empty_title', 'Zatím tu není žádný monitor')}
          hint={t('infra.empty_viewer', 'Které monitory uvidíte, nastaví správce.')}
        />
      </Panel>
    );
  }
  return (
    <Panel data-testid="dashboard-first-run" bodyClassName="py-10">
      <EmptyState
        icon={<Radar />}
        title={t('dashboard.first_run_title', 'Zatím nic nesledujete')}
        hint={t(
          'dashboard.first_run_hint',
          'Přidejte web, server nebo herní službu, nebo připojte router. Přehled se naplní po první kontrole.'
        )}
        action={
          <div className="flex flex-wrap justify-center gap-2">
            <Button asChild size="sm">
              <Link to="/infrastructure?add=1">
                <Plus className="size-4" aria-hidden="true" /> {t('dashboard.first_run_add', 'Přidat první monitor')}
              </Link>
            </Button>
            <Button asChild size="sm" variant="outline">
              <Link to="/api-agents?platform=openwrt">
                <RouterIcon className="size-4" aria-hidden="true" />{' '}
                {t('dashboard.first_run_router', 'Připojit router')}
              </Link>
            </Button>
          </div>
        }
      />
    </Panel>
  );
}
