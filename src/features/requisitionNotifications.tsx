import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { useApi } from '../app/api';
import { Icon } from '../shared/components';

type NotificationItem = { route: string; label: string; group: string; icon: string; count: number };
type Notifications = { items: NotificationItem[]; recentOutcomes: { id: string; position: string; status: string }[]; partial: boolean };

export function RequisitionNotifications() {
    const [revision, setRevision] = useState(0);
    const { data, error } = useApi<Notifications>('notifications', {}, revision);
    const groups = new Map<string, NotificationItem[]>();
    const active = data?.items.filter(item => item.count > 0) ?? [];
    for (const item of active) {
        groups.set(item.group, [...(groups.get(item.group) ?? []), item]);
    }
    const count = active.reduce((total, item) => total + item.count, 0);
    useEffect(() => {
        const refresh = () => setRevision(current => current + 1);
        const timer = window.setInterval(refresh, 45000);
        window.addEventListener('focus', refresh);
        window.addEventListener('rbp-requisition-changed', refresh);
        return () => {
            window.clearInterval(timer);
            window.removeEventListener('focus', refresh);
            window.removeEventListener('rbp-requisition-changed', refresh);
        };
    }, []);
    return <details className="relative shrink-0">
        <summary className="rbp-icon-button relative cursor-pointer list-none"
            aria-label={count ? `Notifications, ${count} pending workflow items` : 'Notifications'} title="Notifications">
            <Icon name="bi-bell" />
            {count > 0 && <span aria-hidden="true" className="absolute -top-1 -right-1 rounded-full bg-red-600 px-1! text-[10px] font-semibold leading-4 text-white">
                {count > 99 ? '99+' : count}
            </span>}
        </summary>
        <section aria-label="Notifications" className="absolute right-0 top-full z-30 mt-2! grid max-h-[min(30rem,70vh)] w-[min(22rem,80vw)] gap-2 overflow-auto rounded-xl border border-slate-200 bg-white p-3! shadow-lg"
            onClick={event => {
                if ((event.target as HTMLElement).closest('a')) {
                    event.currentTarget.closest('details')?.removeAttribute('open');
                }
            }}>
            <div className="flex items-center justify-between gap-2">
                <h2 className="font-semibold text-pfcolor">Notifications</h2>
                <button type="button" className="rbp-icon-button" aria-label="Refresh notifications" title="Refresh notifications"
                    onClick={() => setRevision(current => current + 1)}><Icon name="bi-arrow-clockwise" /></button>
            </div>
            {error ? <p className="text-sm text-slate-600">Notifications could not be loaded.</p> : !data ?
                <p className="text-sm text-slate-600">Loading notifications…</p> : <>
                    {[...groups].map(([group, items]) => <div key={group} className="grid gap-1">
                        <h3 className="px-2! text-xs font-semibold text-slate-600">{group}</h3>
                        {items.map(item => <Link key={item.route} to={`/${item.route}`} className="rbp-page-link">
                            <Icon name={item.icon} /><span className="flex-1">{item.label}</span>
                            <span className="rounded-full bg-sky-50 px-2! text-xs font-semibold text-pfcolor">{item.count}</span>
                        </Link>)}
                    </div>)}
                    {data.partial && <p className="px-2! text-xs text-slate-600">Some queues could not be loaded.</p>}
                    {data.recentOutcomes.map(item => <Link key={item.id} className="rbp-page-link"
                        to={`/jobRequisition?${new URLSearchParams({ request: item.id })}`}>
                        <Icon name={item.status === 'Approved' ? 'bi-check-circle' : 'bi-x-circle'} />
                        <span className="min-w-0 break-words">{item.position} · {item.status}</span>
                    </Link>)}
                    {count === 0 && !data.recentOutcomes.length && <p className="text-sm text-slate-600">No workflow notifications.</p>}
                </>}
        </section>
    </details>;
}
