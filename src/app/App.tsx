import { RequisitionNotifications } from '../features/requisitionNotifications';
import { RecruitmentSetup, recruitmentSetupRoutes } from '../features/recruitmentSetup';
import { useEffect, useId, useRef, useState, type FormEvent } from 'react';
import { Link, Navigate, useLocation, useNavigate } from 'react-router-dom';
import { api, errorMessage, useApi, type Columns, type MenuGroup, type Row, type Session, type User } from './api';
import { SettingsPage, settingsPages } from '../features/settings';
import { EmployeeSetup, IdentityAccess } from '../features/employeeAdmin';
import { UserRoles } from '../features/userRoles';
import { useRbpTab } from './useRbpTab';
import { PayfactorSalaryBands } from '../features/payfactorSalaryBands';
import { MailerTester } from '../features/mailerTester';
import { JobTitlesWorkspace } from '../features/jobTitles';
import { RequisitionWorkspace } from '../features/requisition';
import { CandidateWorkflow } from '../features/candidateWorkflow';
import { RecruitmentOffer } from '../features/recruitmentOffer';
import { JobPosting } from '../features/jobPosting';
import { PostedChannels } from '../features/postedChannels';
import { SourcingTracker } from '../features/sourcingTracker';
import { CandidateEngagement } from '../features/candidateEngagement';
import { CandidateDashboard } from '../features/candidateDashboard';
import { OnboardingOrientation } from '../features/onboardingOrientation';
import { OnboardingHandover } from '../features/onboardingHandover';
import { EmployeeProfileSync } from '../features/employeeProfileSync';
import { Icon, Notice, RecordCards, SummaryCards, Table, Tabs } from '../shared/components';

const pathOf = (path: string) => path.split('?')[0];
const settingsParent = (route: string) => Object.keys(settingsPages).find(key => settingsPages[key].detail === route);

function menuPage<T extends { route: string }>(items: T[], route: string, search: string): T | undefined {
    const current = settingsParent(route) ?? (route + search);
    return items.find(entry => entry.route === current)
        ?? (route === 'documentsList' ? undefined : items.find(entry => pathOf(entry.route) === pathOf(current)));
}

function Brand() {
    return <Link to="/dashboard" className="inline-flex min-w-0 items-center gap-3 text-pfcolor no-underline">
        <span className="grid size-8 shrink-0 place-items-center rounded-xl bg-pfcolor text-base font-extrabold text-white shadow-sm">P</span>
        <span className="truncate text-sm font-bold">Payfactor <span className="text-slate-400">·</span> Recruitment Business Process</span>
    </Link>;
}

function UserProfile({ user, onClose }: { user: User; onClose: () => void }) {
    const dialog = useRef<HTMLDialogElement>(null);
    const title = useId();
    const { data, error } = useApi<{ identityId: string; name: string; department: string; role: string }>('session', { view: 'profile' });
    useEffect(() => { dialog.current?.showModal(); }, []);
    return <dialog ref={dialog} aria-labelledby={title} onClose={onClose}
        className="rbp-dialog fixed inset-0 m-auto! max-h-[90dvh] w-[min(92vw,28rem)] overflow-auto rounded-xl border border-slate-200 bg-white p-0! shadow-xl">
        <div className="flex items-center justify-between gap-3 border-b border-slate-200 px-5! py-4!">
            <h2 id={title} className="font-semibold text-pfcolor">User details</h2>
            <form method="dialog">
                <button type="submit" className="rbp-icon-button" aria-label="Close user details"><Icon name="bi-x-lg" /></button>
            </form>
        </div>
        <div className="space-y-3! px-5! py-4!">
            <p className="break-words font-semibold text-slate-900">{data?.name ?? user.name}</p>
            {error ? <Notice error>{error}</Notice> : !data ? <Notice>Loading user details…</Notice> :
                <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-2 text-sm">
                    <dt className="text-slate-600">Identity ID</dt><dd className="break-words">{data.identityId}</dd>
                    <dt className="text-slate-600">Department</dt><dd className="break-words">{data.department}</dd>
                    <dt className="text-slate-600">Recruitment role</dt><dd className="break-words">{data.role}</dd>
                </dl>}
        </div>
    </dialog>;
}

function Login({ session, update }: { session: Session; update: (session: Session) => void }) { 
    const navigate = useNavigate();
    const { pathname, search } = useLocation();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    async function submit(event: FormEvent<HTMLFormElement>) { 
        event.preventDefault();
        const values = new FormData(event.currentTarget);
        setError('');
        setBusy(true);
        try {
            const signedIn = await api<Session>('login', {}, { csrf: session.csrf, body: {
                username: values.get('username'), password: values.get('password'),
            } });
            const route = pathname.slice(1);
            const items = signedIn.user?.menu.flatMap(group => group.items) ?? [];
            if (route !== 'dashboard' && !menuPage(items, route, search)) {
                navigate('/dashboard', { replace: true });
            }
            update(signedIn);
        } catch (failure) {
            setError(errorMessage(failure));
        } finally {
            setBusy(false);
        }
    }
    return <main className="grid min-h-dvh place-items-center p-4!">
        <div className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-7! shadow-sm">
            <Brand />
            <h1 className="my-5! text-xl font-semibold text-slate-900">Sign in to Payfactor RBP</h1>
            {error && <Notice error>{error}</Notice>}
            <form onSubmit={submit} className="space-y-4!">
                <label className="grid gap-1.5 text-sm font-medium">Username
                    <input name="username" required autoComplete="username" className="rbp-field px-3! py-2!" />
                </label>
                <label className="grid gap-1.5 text-sm font-medium">Password
                    <input name="password" required type="password" autoComplete="current-password" className="rbp-field px-3! py-2!" />
                </label>
                <button type="submit" disabled={busy} className="w-full rounded-lg bg-pfcolor px-4! py-2.5! font-semibold text-white disabled:opacity-60">
                    {busy ? 'Signing in…' : 'Sign in'}
                </button>
            </form>
        </div>
    </main>;
}

function Navigation({ groups, current, expanded, close }: {
    groups: MenuGroup[]; current: string; expanded: boolean; close: () => void;
}) {
    const initial = groups.find(group => group.items.some(item => pathOf(item.route) === pathOf(current)))?.label;
    const [groupOpen, setGroupOpen] = useState(initial);
    const [tooltip, setTooltip] = useState<{ label: string; top: number; left: number }>();
    const [flyout, setFlyout] = useState<{ label: string; top: number; left: number }>();
    const closeTimer = useRef<number>(0);
    useEffect(() => () => window.clearTimeout(closeTimer.current), []);
    function showFlyout(label: string, trigger: HTMLElement) {
        window.clearTimeout(closeTimer.current);
        setTooltip(undefined);
        const rect = trigger.getBoundingClientRect();
        const rail = trigger.closest('.rbp-drawer')?.getBoundingClientRect();
        setFlyout({ label, top: Math.min(rect.top, window.innerHeight - 170), left: (rail?.right ?? rect.right) - 2 });
    }
    function tooltipEvents(label: string) {
        function show(target: HTMLElement) {
            if (expanded) return;
            setFlyout(undefined);
            const icon = target.querySelector('.bi') ?? target;
            const rect = icon.getBoundingClientRect();
            setTooltip({ label, top: rect.top + rect.height / 2, left: rect.right + 7 });
        }
        const hide = () => setTooltip(undefined);
        return {
            onPointerEnter: (event: React.PointerEvent<HTMLElement>) => show(event.currentTarget),
            onFocus: (event: React.FocusEvent<HTMLElement>) => show(event.currentTarget),
            onPointerLeave: hide,
            onBlur: hide,
        };
    }
    return <>
        <Link to="/dashboard" className={`divMenu no-underline! ${current === 'dashboard' ? 'menu-current' : ''}`}
            aria-label="Dashboard" onClick={close} {...tooltipEvents('Dashboard')}>
            <Icon name="bi-grid-1x2" /><span className="min-w-0 truncate">Dashboard</span>
        </Link>
        {groups.map((group, index) => {
            const open = expanded && groupOpen === group.label;
            const preview = !expanded && flyout?.label === group.label ? flyout : undefined;
            const settings = group.items.filter(item => item.section === 'Settings');
            const renderLink = (item: MenuGroup['items'][number]) =>
                <Link key={item.route} to={`/${item.route}`} onClick={() => { setFlyout(undefined); close(); }}
                    className={current === item.route ? 'submenu-current' : ''}
                    aria-current={current === item.route ? 'page' : undefined}>
                    <Icon name={item.icon} /><span className="min-w-0 truncate">{item.label}</span>
                </Link>;
            return <section key={group.label}
                onPointerEnter={() => window.clearTimeout(closeTimer.current)}
                onPointerLeave={event => {
                    if (!expanded && !event.currentTarget.contains(document.activeElement)) {
                        closeTimer.current = window.setTimeout(() => setFlyout(undefined), 140);
                    }
                }}
                onBlur={event => {
                    if (!expanded && !event.currentTarget.contains(event.relatedTarget)) setFlyout(undefined);
                }}
                onKeyDown={event => {
                    if (event.key === 'Escape' && preview) {
                        event.currentTarget.querySelector('button')?.focus();
                        setFlyout(undefined);
                    }
                }}>
                <button type="button" aria-label={group.label} aria-expanded={open || !!preview}
                    onPointerEnter={event => { if (!expanded && event.pointerType !== 'touch') showFlyout(group.label, event.currentTarget); }}
                    aria-controls={`rbp-menu-${index}`}
                    className={`divMenu ${group.items.some(item => pathOf(item.route) === pathOf(current)) ? 'menu-current' : ''}`}
                    onClick={event => {
                        if (expanded) {
                            setGroupOpen(open ? undefined : group.label);
                            return;
                        }
                        showFlyout(group.label, event.currentTarget);
                        const section = event.currentTarget.parentElement;
                        requestAnimationFrame(() => section?.querySelector('a')?.focus());
                    }}>
                    <Icon name={group.icon} /><span className="min-w-0 truncate">{group.label}</span>
                    <span className="ml-auto!"><Icon name={open ? 'bi-chevron-down' : 'bi-chevron-right'} /></span>
                </button>
                <div id={`rbp-menu-${index}`} hidden={!open && !preview}
                    className={`rbp-submenu divSubMenu space-y-1! ${preview ? 'rbp-menu-flyout' : ''}`}
                    style={preview ? {
                        top: preview.top,
                        left: preview.left,
                        maxHeight: `min(55dvh, calc(100dvh - ${preview.top + 12}px))`,
                    } : undefined}>
                    {preview && <div className="rbp-menu-flyout-title">{group.label}</div>}
                    {group.items.filter(item => !item.section).map(renderLink)}
                    {settings.length > 0 && <details className="group/settings"
                        open={settings.some(item => pathOf(item.route) === pathOf(current)) || undefined}>
                        <summary className="flex cursor-pointer list-none items-center gap-2.5 rounded-md px-3! py-2! hover:bg-sky-50 [&::-webkit-details-marker]:hidden">
                            <Icon name="bi-gear" /><span className="flex-1">Settings</span>
                            <span className="group-open/settings:rotate-90"><Icon name="bi-chevron-right" /></span>
                        </summary>
                        <div className="ml-3! border-l border-slate-200 pl-1!">{settings.map(renderLink)}</div>
                    </details>}
                </div>
            </section>;
        })}
        {!expanded && tooltip && <span aria-hidden="true" className="rbp-menu-tooltip"
            style={{ top: tooltip.top, left: tooltip.left }}>{tooltip.label}</span>}
    </>;
}

type WorkspaceData = { tabs?: { label: string; columns: Columns; rows: Row[] }[]; forUpgrade?: boolean };

function Workspace({ route, search, revision = 0, cards = false }: { route: string; search: string; revision?: number; cards?: boolean }) {
    const { data, error } = useApi<WorkspaceData>('workspace', { route, mode: new URLSearchParams(search).get('mode') ?? '' }, revision);
    const [index, setIndex] = useState(route === 'jobRequisition' && new URLSearchParams(search).get('tab') === 'approval' ? 1 : 0);
    if (error) return <Notice error>{error}</Notice>;
    if (!data) return <Notice>Loading…</Notice>;
    if (data.forUpgrade) return <section className="grid min-h-64 place-items-center rounded-xl border border-slate-200 bg-slate-50 p-6!">
        <div className="grid justify-items-center gap-3 text-center">
            <span className="grid size-12 place-items-center rounded-full bg-sky-100 text-xl text-pfcolor"><Icon name="bi-tools" /></span>
            <h2 className="text-lg font-semibold">Planned for a future release</h2>
            <p className="text-sm text-slate-600">This feature is currently unavailable.</p>
        </div>
    </section>;
    const tabs = data.tabs ?? [];
    const active = tabs[index];
    const Records = cards ? RecordCards : Table;
    const totals = route === 'jobRequisitionDashboard'
        ? Object.fromEntries(tabs.map(tab => [tab.label, tab.rows.length]))
        : route === 'interviewDashboard' ? {
            Interviews: tabs[0]?.rows.length ?? 0,
            Positions: new Set(tabs[0]?.rows.map(row => row.jobTitle).filter(Boolean)).size,
        } : null;
    return <div className="grid gap-4">
        {totals && <SummaryCards counts={totals} />}
        {tabs.length > 1 ? <Tabs labels={tabs.map(tab => tab.label)} selected={index} onSelect={setIndex}>
            {active && <Records key={active.label} columns={active.columns} rows={active.rows} />}
        </Tabs> : active && <Records columns={active.columns} rows={active.rows} />}
    </div>;
}

function Dashboard({ user }: { user: User }) {
    const [now, setNow] = useState(new Date());
    const { data, error } = useApi<{
        activity: { route: string; label: string; icon: string; count: number }[];
        stages: Record<string, number> | null;
        onboarding: Record<string, number> | null;
    }>('dashboard', {});
    useEffect(() => {
        const timer = window.setInterval(() => setNow(new Date()), 1000);
        return () => window.clearInterval(timer);
    }, []);
    return <>
        <div className="mb-5! flex flex-wrap items-center justify-between gap-4 border-b border-slate-200 pt-3! pb-7!">
            <div className="flex items-center gap-3">
                <span className="hidden w-11 animate-pulse text-2xl text-pfcolor sm:block"><Icon name="bi-hand-index-thumb" /></span>
                <div><h1 className="text-2xl font-bold text-pfcolor">Welcome back, {user.name}!</h1>
                    <p className="mt-1! text-sm text-slate-500">Track recruitment activity across your hiring workflow.</p></div>
            </div>
            <time dateTime={now.toISOString()} className="rounded-md bg-sky-50 px-3! py-2! text-sm text-pfcolor">
                {new Intl.DateTimeFormat('en-SG', { dateStyle: 'medium', timeStyle: 'medium', timeZone: 'Asia/Singapore' }).format(now)}
            </time>
        </div>
        {error && <Notice error>{error}</Notice>}
        {data && (data.activity.length > 0 || data.stages || data.onboarding) && <section className="mb-6! rounded-xl border border-slate-200 p-6!">
            <h2 className="mb-5! flex items-center gap-2 font-semibold text-pfcolor"><Icon name="bi-grid-1x2" /> Recruitment Activity</h2>
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                {data.activity.map(item => <Link key={item.route} to={`/${item.route}`}
                    className="grid gap-2 rounded-xl border border-slate-200 p-4! text-slate-700 shadow-sm hover:border-sky-300 hover:bg-sky-50">
                    <span className="flex items-center justify-between"><span className="grid size-9 place-items-center rounded-lg bg-sky-50 text-pfcolor">
                        <Icon name={item.icon} /></span><strong className="text-2xl tabular-nums">{item.count.toLocaleString()}</strong></span>
                    <span className="flex items-center justify-between text-sm font-semibold">{item.label}<Icon name="bi-arrow-right" /></span>
                </Link>)}
            </div>
            <div className="mt-5! grid gap-4 lg:grid-cols-2">
                {data.stages && <MetricCard title="Recruitment Pipeline" link="/candidateDashboard" linkText="View applicants"
                    metrics={data.stages} />}
                {data.onboarding && <MetricCard title="Onboarding Readiness" link="/handoverstartDateAndOrientation"
                    linkText="Start Date & Orientation" metrics={data.onboarding} />}
            </div>
        </section>}
        <section className="rounded-xl border border-slate-200 p-6!">
            <h2 className="mb-5! flex items-center gap-2 font-semibold text-pfcolor"><Icon name="bi-grid-1x2" /> Recruitment Overview</h2>
            <div className="grid gap-4 md:grid-cols-2">
                {user.menu.map(group => <article key={group.label} className="rounded-xl border border-slate-200 p-5!">
                    <h3 className="mb-3! flex items-center gap-2 font-semibold text-slate-700">
                        <span className="grid size-9 place-items-center rounded-lg bg-sky-50 text-pfcolor"><Icon name={group.icon} /></span>{group.label}
                    </h3>
                    <ul className="flex flex-wrap gap-x-4 gap-y-2">
                        {group.items.map(item => <li key={item.route}><Link className="text-sm font-medium text-pfcolor hover:underline"
                            to={`/${item.route}`}>{item.label}</Link></li>)}
                    </ul>
                </article>)}
            </div>
        </section>
    </>;
}

function MetricCard({ title, metrics, link, linkText }: {
    title: string; metrics: Record<string, number>; link: string; linkText: string;
}) {
    const entries = Object.entries(metrics);
    return <article className="space-y-3! rounded-xl border border-slate-200 p-5!">
        <h3 className="font-semibold text-slate-700">{title}</h3>
        {entries.length ? <dl className="divide-y divide-slate-100">
            {entries.map(([label, count]) => <div key={label} className="flex justify-between py-2! text-sm">
                <dt>{label}</dt><dd className="font-semibold tabular-nums">{count.toLocaleString()}</dd>
            </div>)}
        </dl> : <p className="text-sm text-slate-500">No applicants in this reporting period.</p>}
        <Link className="inline-flex items-center gap-2 text-sm font-semibold text-pfcolor hover:underline" to={link}>
            {linkText}<Icon name="bi-arrow-right" />
        </Link>
    </article>;
}

function PageSearch({ items, onClose }: {
    items: (MenuGroup['items'][number] & { group: string })[]; onClose: () => void;
}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const [query, setQuery] = useState('');
    useEffect(() => {
        const element = dialog.current;
        element?.showModal();
        return () => element?.close();
    }, []);
    const results = [{ label: 'Dashboard', group: 'Recruitment', icon: 'bi-grid-1x2', route: 'dashboard' }, ...items]
        .filter(item => query.trim().toLowerCase().split(/\s+/).every(word =>
            `${item.label} ${item.group}`.toLowerCase().includes(word)));
    return <dialog ref={dialog} aria-label="Search pages" onCancel={event => { event.preventDefault(); onClose(); }}
        onClick={event => { if (event.target === event.currentTarget) onClose(); }}
        className="rbp-dialog rbp-search-dialog">
        <div className="flex items-center gap-3 border-b border-slate-200 p-4!">
            <Icon name="bi-search" />
            <input autoFocus type="search" aria-label="Find an RBP page" placeholder="Search pages…" value={query}
                onChange={event => setQuery(event.target.value)} className="min-w-0 flex-1 outline-none"
                onKeyDown={event => {
                    if (event.key === 'ArrowDown') {
                        event.preventDefault();
                        dialog.current?.querySelector<HTMLAnchorElement>('li a')?.focus();
                    }
                }} />
            <button type="button" aria-label="Close search" onClick={onClose} className="rbp-icon-button"><Icon name="bi-x-lg" /></button>
        </div>
        <ul className="max-h-[55dvh] overflow-auto p-2!">
            {results.map(item => <li key={item.group + item.route}><Link to={`/${item.route}`} onClick={onClose}
                className="flex items-center gap-3 rounded-lg px-3! py-2.5! text-slate-800 hover:bg-sky-50 focus-visible:bg-sky-50">
                <Icon name={item.icon} /><span className="min-w-0 flex-1 font-medium">{item.label}</span>
                <span className="text-xs text-slate-500">{item.group}</span>
            </Link></li>)}
            {results.length === 0 && <li className="p-3! text-sm text-slate-500">No matching pages.</li>}
        </ul>
    </dialog>;
}

function Shell({ session, user, update }: { session: Session; user: User; update: (session: Session) => void }) {
    const { pathname, search } = useLocation();
    const route = pathname.slice(1);
    const parent = settingsParent(route);
    const current = parent ?? (route + search);
    const items = user.menu.flatMap(group => group.items.map(item => ({ ...item, group: group.label })));
    const item = menuPage(items, route, search);
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [drawerTab, setDrawerTab] = useState(0);
    const [profileOpen, setProfileOpen] = useState(false);
    const storageKey = `rbp:starred:${user.id}`;
    const [starred, setStarred] = useState<string[]>(() => {
        try {
            const saved: unknown = JSON.parse(localStorage.getItem(storageKey) ?? '[]');
            return Array.isArray(saved) ? saved.filter(value => typeof value === 'string') : [];
        } catch {
            return [];
        }
    });
    const [history, setHistory] = useState<string[]>([]);
    const dashboardItem = { route: 'dashboard', label: 'Dashboard', icon: 'bi-grid-1x2', group: 'Recruitment' };
    const currentPage = current === 'dashboard' ? dashboardItem : item;
    const available = new Map([dashboardItem, ...items].map(entry => [entry.route, entry]));
    useEffect(() => {
        if (!currentPage) return;
        const visitedRoute = currentPage.route;
        setHistory(previous => [visitedRoute, ...previous.filter(entry => entry !== visitedRoute)].slice(0, 12));
    }, [currentPage?.route]);
    function toggleStar(route: string) {
        const next = starred.includes(route) ? starred.filter(entry => entry !== route) : [...starred, route];
        setStarred(next);
        try {
            localStorage.setItem(storageKey, JSON.stringify(next));
        } catch {
            // Keep the current tab usable when browser storage is unavailable.
        }
    }
    const [searchOpen, setSearchOpen] = useState(false);
    const drawerTrigger = useRef<HTMLButtonElement>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    useEffect(() => {
        function onKey(event: KeyboardEvent) {
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
                event.preventDefault();
                setDrawerOpen(false);
                setSearchOpen(open => !open);
            }
            if (event.key === 'Escape' && drawerOpen) {
                setDrawerOpen(false);
                drawerTrigger.current?.focus();
            }
        }
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [drawerOpen]);
    async function mutate(action: string, body: object) {
        setBusy(true);
        setError('');
        try {
            update(await api<Session>(action, {}, { csrf: session.csrf, body }));
        } catch (failure) {
            setError(errorMessage(failure));
        } finally {
            setBusy(false);
        }
    }
    if (!route || route === 'login') return <Navigate to="/dashboard" replace />;
    return <div className="rbp-app">
        <header className="rbp-topbar">
            <div className="flex min-w-0 items-center gap-3">
                <button ref={drawerTrigger} type="button" className="rbp-icon-button" aria-label="Toggle navigation"
                    aria-expanded={drawerOpen} aria-controls="rbp-drawer" onClick={() => setDrawerOpen(open => !open)}>
                    <Icon name="bi-layout-sidebar" />
                </button>
                <button type="button" aria-label="Search pages" className="rbp-search-trigger" onClick={() => {
                    setDrawerOpen(false);
                    setSearchOpen(true);
                }}><Icon name="bi-search" /><span className="hidden sm:inline">Search pages</span><kbd className="hidden xl:inline">Ctrl K</kbd></button>
                <details key={current} className="relative shrink-0">
                    <summary className="rbp-icon-button cursor-pointer list-none" aria-label="Page history" title="Page history">
                        <Icon name="bi-clock-history" />
                    </summary>
                    <div className="rbp-history">
                        <h2 className="px-3! py-2! text-xs font-semibold uppercase text-slate-500">Recent pages</h2>
                        {history.filter(entry => entry !== currentPage?.route).map(entry => {
                            const page = available.get(entry);
                            return page && <Link key={entry} className="rbp-page-link" to={`/${entry}`}><Icon name={page.icon} />{page.label}</Link>;
                        })}
                        {history.every(entry => entry === currentPage?.route) && <p className="px-3! py-2! text-sm text-slate-500">No previous pages.</p>}
                    </div>
                </details>
                {currentPage && <div className="hidden min-w-0 items-center gap-2 md:flex">
                    <span className="truncate text-sm font-semibold text-pfcolor">{currentPage.group} / {currentPage.label}</span>
                    <button type="button" className="rbp-icon-button" aria-label={starred.includes(currentPage.route) ? 'Unstar this page' : 'Star this page'}
                        aria-pressed={starred.includes(currentPage.route)} onClick={() => toggleStar(currentPage.route)}>
                        <Icon name={starred.includes(currentPage.route) ? 'bi-star-fill' : 'bi-star'} />
                    </button>
                </div>}
            </div>
            <div className="flex shrink-0 items-center gap-2">
                <RequisitionNotifications key={current + session.mode} />
                {session.mode === 'standalone' && <button type="button" aria-label="Sign out" title="Sign out" disabled={busy}
                    className="rbp-icon-button" onClick={() => void mutate('logout', {})}><Icon name="bi-box-arrow-right" /></button>}
            </div>
        </header>
        <div aria-hidden="true" className="rbp-rail-background" />
        {drawerOpen && <button type="button" aria-label="Close navigation" className="rbp-drawer-dismiss" onClick={() => setDrawerOpen(false)} tabIndex={-1} />}
        <aside id="rbp-drawer" className={`rbp-drawer ${drawerOpen ? 'rbp-drawer-expanded' : 'rbp-drawer-compact'}`} aria-label="Main navigation">
            {drawerOpen && <div className="flex items-center gap-2 border-b border-slate-200 px-3! pb-4!">
                <Brand />
                {currentPage && <button type="button" className="rbp-icon-button shrink-0 md:hidden"
                    aria-label={starred.includes(currentPage.route) ? 'Unstar this page' : 'Star this page'}
                    aria-pressed={starred.includes(currentPage.route)} onClick={() => toggleStar(currentPage.route)}>
                    <Icon name={starred.includes(currentPage.route) ? 'bi-star-fill' : 'bi-star'} />
                </button>}
            </div>}
            <nav className="min-h-0 flex-1 space-y-1! overflow-y-auto py-2!">
                <Tabs label="Navigation views" labels={['Pages', 'Starred']} selected={drawerTab} onSelect={setDrawerTab} visible={drawerOpen}>
                    <div hidden={drawerOpen && drawerTab !== 0}>
                        <Navigation key={current + String(drawerOpen)} groups={user.menu} current={current} expanded={drawerOpen}
                            close={() => setDrawerOpen(false)} />
                    </div>
                    {drawerOpen && drawerTab === 1 && <div className="space-y-1!">
                        {starred.filter(entry => available.has(entry)).map(entry => {
                            const page = available.get(entry)!;
                            return <div key={entry} className="flex items-center gap-1">
                                <Link to={`/${entry}`} onClick={() => setDrawerOpen(false)} className="rbp-page-link min-w-0 flex-1">
                                    <Icon name={page.icon} /> <span className="truncate">{page.label}</span>
                                </Link>
                                <button className="rbp-icon-button" type="button" aria-label={`Unstar ${page.label}`}
                                    onClick={() => toggleStar(entry)}><Icon name="bi-star-fill" /></button>
                            </div>;
                        })}
                        {!starred.some(entry => available.has(entry)) && <p className="px-3! py-2! text-sm text-slate-500">Star a page from the top bar to keep it here.</p>}
                    </div>}
                </Tabs>
            </nav>
            <div className="border-t border-slate-200 pt-3!">
                <button type="button" aria-label={`Show user details for ${user.name}`} title="User details" aria-haspopup="dialog"
                    onClick={() => setProfileOpen(true)}
                    className={`flex w-full items-center gap-3 rounded-lg text-left hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-pfcolor ${drawerOpen ? 'px-3!' : 'justify-center'}`}>
                    <span className="grid size-8 shrink-0 place-items-center rounded-full bg-sky-100 font-bold text-pfcolor">{user.name.slice(0, 1).toUpperCase()}</span>
                    {drawerOpen && <span className="truncate font-medium">{user.name}</span>}
                </button>
            </div>
        </aside>
        {profileOpen && <UserProfile user={user} onClose={() => setProfileOpen(false)} />}
        {searchOpen && <PageSearch items={items} onClose={() => setSearchOpen(false)} />}
        <main className="rbp-main">
            <section className="rbp-feed">
                {error && <Notice error>{error}</Notice>}
                {route === 'dashboard' ? <Dashboard user={user} /> : <div key={session.mode} className="rounded-2xl border border-slate-200 p-5!">
                    <header className="mb-5! border-b border-slate-200 pb-3!"><h1 className="text-xl font-bold text-pfcolor">{item?.label ?? 'Page unavailable'}</h1></header>
                    {!item ? <>
                        <Notice error>You do not have access to this page.</Notice>
                        <Link to="/dashboard" className="mt-2! inline-flex items-center gap-2 text-sm font-semibold text-pfcolor hover:underline">
                            <Icon name="bi-arrow-left" /> Go to Dashboard
                        </Link>
                    </> :
                        route === 'employeeSetup' ? <EmployeeSetup csrf={session.csrf} /> :
                        route === 'identityAccess' ? <IdentityAccess csrf={session.csrf} /> :
                        route === 'setupJobUserRoles' ? <UserRoles csrf={session.csrf} currentUser={user.id} /> :
                        route === 'setupPayfactorSalaryBands' ? <PayfactorSalaryBands csrf={session.csrf} /> :
                        route === 'mailerTester' ? <MailerTester csrf={session.csrf} /> :
                        recruitmentSetupRoutes.has(route) ? <RecruitmentSetup key={route + search} route={route}
                            mode={new URLSearchParams(search).get('mode') ?? ''} csrf={session.csrf} /> :
                        route === 'setupJobTitlesAndPositionMaster' ? <JobTitlesWorkspace session={session} /> :
                        ['applicantList', 'myInterviews', 'interviewOutcomeAndStageTransition', 'interviewSchedulingAndCoordination'].includes(route)
                            ? <CandidateWorkflow key={route} route={route} csrf={session.csrf} /> :
                        ['finalselectionofferofferPackageBulider', 'finalselectionofferaApproval', 'finalselectionofferLogAndOutcome'].includes(route) ? <RecruitmentOffer key={route} route={route} csrf={session.csrf} /> :
                        (route === 'forPosting' || route === 'draftPosting') ? <JobPosting key={route} route={route} csrf={session.csrf} /> :
                        route === 'postedPosting' ? <PostedChannels csrf={session.csrf} /> :
                        route === 'sourcingTracker' ? <SourcingTracker csrf={session.csrf} /> :
                        route === 'candidateEngagement' ? <CandidateEngagement key={route} csrf={session.csrf} /> :
                        route === 'candidateDashboard' ? <CandidateDashboard csrf={session.csrf} /> :
                        route === 'jobRequisition' ? <RequisitionWorkspace key={search} csrf={session.csrf} search={search} mode={session.mode} /> :
                        (route === 'finalselectionofferhandOver' || route === 'handoverDashaboard') ? <OnboardingHandover key={route} route={route} csrf={session.csrf} /> :
                        route === 'handoverstartDateAndOrientation' ? <OnboardingOrientation csrf={session.csrf} /> :
                        route === 'handoverEmployeeProfileSync' ? <EmployeeProfileSync csrf={session.csrf} /> :
                        settingsPages[route] || parent ? <SettingsPage key={route + search + session.mode} route={route} session={session} /> :
                            <Workspace key={route + search} route={route} search={search}
                                cards={user.menu.some(group => group.label === 'Settings' && group.items.some(link => pathOf(link.route) === route))} />}
                </div>}
            </section>
        </main>
        <footer className="rbp-footer"><p>© {new Date().getFullYear()} Recruitment Business Process. All rights reserved.</p></footer>
    </div>;
}

function KioskApp({ session, update }: { session: Session; update: (session: Session) => void }) {
    const tab = useRbpTab();
    const launcher = '/api/rbp-launch/index.php';
    const attemptKey = 'rbp-admin-handoff-attempted';
    const hasKioskContext = !!(session.kioskContext?.username && session.kioskContext?.database);
    useEffect(() => {
        if (tab !== 'active') return;
        try {
            if (session.kioskSession) {
                sessionStorage.removeItem(attemptKey);
            } else if (hasKioskContext && !sessionStorage.getItem(attemptKey)) {
                sessionStorage.setItem(attemptKey, '1');
                window.location.replace(launcher);
            }
        } catch {
            // The launcher link remains available when session storage is blocked.
        }
    }, [tab, session.kioskSession, hasKioskContext]);
    if (tab === 'blocked') return <Notice>RBP is already open in another tab. Close that tab to continue here.</Notice>;
    if (tab === 'unavailable') return <Notice error>RBP could not check for another open tab. Enable browser storage and reload.</Notice>;
    if (tab !== 'active') return <Notice>Opening Payfactor RBP…</Notice>;
    if (session.kioskContext) {
        return hasKioskContext
            ? <Notice>Opening Payfactor RBP… <a className="underline" href={launcher}>Continue with Payfactor Admin</a></Notice>
            : <Notice>Open RBP from the Payfactor kiosk to load your username and database.</Notice>;
    }
    return session.user && <Shell session={session} user={session.user} update={update} />;
}

export function App() {
    const { data, error } = useApi<Session>('session', {});
    const [sessionUpdate, setSessionUpdate] = useState<Session>();
    const session = sessionUpdate ?? data;
    if (error) return <Notice error>{error}</Notice>;
    if (!session) return <Notice>Loading Payfactor RBP…</Notice>;
    if (session.kioskSession || session.kioskContext) return <KioskApp session={session} update={setSessionUpdate} />;
    return session.user ? <Shell session={session} user={session.user} update={setSessionUpdate} /> :
        <Login session={session} update={setSessionUpdate} />;
}
