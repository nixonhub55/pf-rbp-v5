import { useEffect, useState } from 'react';

export type Mode = 'standalone' | 'integrated';
export type MenuItem = { label: string; route: string; icon: string; dashboard?: boolean; section?: 'Settings' };
export type MenuGroup = { label: string; icon: string; items: MenuItem[] };
export type User = { id: string; name: string; role: number; menu: MenuGroup[] };
export type Session = {
    user: User | null;
    csrf: string;
    mode: Mode;
    kioskSession: boolean;
    kioskContext: { username: string; database: string } | null;
};
export type Row = Record<string, string | number | boolean | null>;
export type Columns = Record<string, string>;

const apiBase = new URL('./api/', document.baseURI);

export async function api<T>(
    action: string,
    query: Record<string, string> = {},
    mutation?: { csrf: string; body: object },
    signal?: AbortSignal,
): Promise<T> {
    const url = new URL(`${action}/index.php`, apiBase);
    url.search = new URLSearchParams(query).toString();
    const response = await fetch(url, {
        signal,
        ...(mutation && {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': mutation.csrf },
            body: JSON.stringify(mutation.body),
        }),
    });
    if (!response.headers.get('content-type')?.includes('application/json')) {
        throw new Error(`The API returned a non-JSON response (HTTP ${response.status}) at ${url.pathname}.`);
    }
    const payload = await response.json().catch(() => {
        throw new Error(`The API returned invalid JSON (HTTP ${response.status}) at ${url.pathname}.`);
    });
    if (!response.ok) {
        throw new Error(payload.message ?? `The API request failed (HTTP ${response.status}).`);
    }
    return payload as T;
}

export const errorMessage = (error: unknown): string => error instanceof Error ? error.message : 'The request failed.';

export type EmailResult = { emailWarning?: string };

export function withEmailWarning(message: string, result: EmailResult): string {
    return result.emailWarning ? `${message} ${result.emailWarning}` : message;
}

export function useApi<T>(action: string, query: Record<string, string>, revision = 0) {
    const queryKey = JSON.stringify(query);
    const [state, setState] = useState<{ data?: T; error?: string }>({});
    useEffect(() => {
        const controller = new AbortController();
        setState({});
        api<T>(action, JSON.parse(queryKey), undefined, controller.signal)
            .then(data => setState({ data }))
            .catch(error => {
                if (!controller.signal.aborted) setState({ error: errorMessage(error) });
            });
        return () => controller.abort();
    }, [action, queryKey, revision]);
    return state;
}
