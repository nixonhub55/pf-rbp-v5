import { useState } from 'react';
import { api, errorMessage, useApi } from '../app/api';
import { Confirm, display, Notice, Table } from '../shared/components';

type Role = { code: string; name: string };
type Assignment = { roleId: string; roleName: string };
type Employee = Assignment & { identityId: string; fullName: string; departmentName: string | null };
const query = { view: 'roles' };

export function UserRoles({ csrf, currentUser }: { csrf: string; currentUser: string }) {
    const { data, error } = useApi<{ rows: Employee[]; roles: Role[] }>('employee-admin', query);
    const [changes, setChanges] = useState<Record<string, Assignment>>({});
    const [pending, setPending] = useState<{ id: string; name: string; role: Role; previousRole: string }>();
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState('');
    const [message, setMessage] = useState('');

    async function save() {
        if (!pending) return;
        setBusy(true);
        setFailure('');
        try {
            const saved = await api<Assignment>('employee-admin', query, {
                csrf, body: { identityId: pending.id, role: pending.role.code, previousRole: pending.previousRole },
            });
            setChanges(previous => ({ ...previous, [pending.id]: saved }));
            setMessage(`Recruitment role updated for ${pending.name}.`);
            setPending(undefined);
        } catch (error) {
            setFailure(errorMessage(error));
        } finally {
            setBusy(false);
        }
    }

    if (error) return <Notice error>{error}</Notice>;
    if (!data) return <Notice>Loading user roles…</Notice>;
    return <>
        {message && <Notice>{message}</Notice>}
        <Table columns={{ fullName: 'Employee', identityId: 'Employee ID', departmentName: 'Department', roleName: 'Recruitment role' }}
            rows={data.rows.map(row => ({ ...row, ...changes[row.identityId] }))}
            renderCell={(key, row) => {
                if (key !== 'roleName') return undefined;
                const id = String(row.identityId);
                if (id.toLowerCase() === currentUser.toLowerCase()) return display(row.roleName);
                const roleId = String(row.roleId);
                const name = display(row.fullName);
                return <select className="rbp-field w-full min-w-36 px-2! py-1!"
                    aria-label={`Recruitment role for ${name} (${id})`} value={roleId}
                    onChange={event => {
                        const role = data.roles.find(option => option.code === event.target.value);
                        if (!role || role.code === roleId) return;
                        setFailure('');
                        setPending({ id, name, role, previousRole: roleId });
                    }}>
                    {!data.roles.some(role => role.code === roleId) &&
                        <option value={roleId} disabled>{display(row.roleName)}</option>}
                    {data.roles.map(role => <option key={role.code} value={role.code}>{role.name}</option>)}
                </select>;
            }} />
        {pending && <Confirm title={`Change ${pending.name}’s recruitment role to ${pending.role.name}?`}
            busy={busy} error={failure} onCancel={() => setPending(undefined)} onSave={save} />}
    </>;
}
