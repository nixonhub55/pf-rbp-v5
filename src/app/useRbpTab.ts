import { useEffect, useState } from 'react';

export function useRbpTab() {
    const [state, setState] = useState<'checking' | 'active' | 'blocked' | 'unavailable'>('checking');

    useEffect(() => {
        const path = new URL('./', document.baseURI).pathname;
        const key = `payfactor-rbp-tab:${path}`;
        if (navigator.locks) {
            const controller = new AbortController();
            let release = () => {};
            setState('blocked');
            void navigator.locks.request(key, { signal: controller.signal }, () => {
                setState('active');
                return new Promise<void>(resolve => { release = resolve; });
            }).catch(() => {
                if (!controller.signal.aborted) setState('unavailable');
            });
            return () => {
                controller.abort();
                release();
            };
        }

        // The live HTTP deployment cannot use Web Locks.
        const owner = crypto.getRandomValues(new Uint32Array(4)).join('-');
        const leaseDuration = 75_000;
        const readLease = (): { owner: string; expires: number } | null => JSON.parse(localStorage.getItem(key) ?? 'null');
        function check(renew: boolean) {
            try {
                const lease = readLease();
                const now = Date.now();
                if (lease && lease.owner !== owner && lease.expires > now) {
                    setState('blocked');
                    return;
                }
                if (!lease || lease.owner !== owner || renew) {
                    localStorage.setItem(key, JSON.stringify({ owner, expires: now + leaseDuration }));
                }
                setState(readLease()?.owner === owner ? 'active' : 'blocked');
            } catch {
                setState('unavailable');
            }
        }
        function release() {
            try {
                if (readLease()?.owner === owner) localStorage.removeItem(key);
            } catch {
                // Storage is unavailable, so there is no lease to release.
            }
        }
        const onStorage = (event: StorageEvent) => {
            if (event.key === key || event.key === null) check(false);
        };
        const onPageShow = () => check(true);
        const interval = window.setInterval(() => check(true), 3000);
        window.addEventListener('storage', onStorage);
        window.addEventListener('pagehide', release);
        window.addEventListener('pageshow', onPageShow);
        check(true);
        return () => {
            window.clearInterval(interval);
            window.removeEventListener('storage', onStorage);
            window.removeEventListener('pagehide', release);
            window.removeEventListener('pageshow', onPageShow);
            release();
        };
    }, []);

    return state;
}
