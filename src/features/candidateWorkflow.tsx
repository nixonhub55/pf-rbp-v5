import { SearchableSelect } from '../shared/SearchableSelect';
import { useState } from 'react';
import { api, errorMessage, type Row, useApi, withEmailWarning } from '../app/api';
import { Action, Confirm, display, FormActions, Icon, Notice, Table, Tabs } from '../shared/components';

type ScreeningState = {
    answers?: string; questions?: ScreeningQuestion[]; screeningSaved?: boolean;
    screeningResponses?: { group: string; question: string; answer: string }[];
};
type Activity = ScreeningState & {
    candidate: Row; decisions?: { code: string; name: string; rationales: { id: string; val: string }[] }[];
    ratings?: { code: string; name: string; rate: number }[]; feedback?: Row[]; canAdvance?: boolean;
    profile?: Row | null; scorecard?: { code: string; name: string }[]; hasResult?: boolean; tracks?: Row[]; times?: { val: string; txt: string }[];
    reschedule?: boolean;
    profileCollections?: [Row[], Row[], string[]] | [];
    previousResponses?: InterviewResponse[];
    interviewOutcome?: { complete: boolean; lastStage: boolean; interviewerCount: number } | null;
    overview?: { heat: number | null; remarks: string | null; contact: boolean }; notes?: Row[];
};
type InterviewResponse = { id: string; date: string; interviewer: string; note: string; strength: string; improve: string;
    recommendation: string; scores: { code: string; criterion: string; score: number }[] };
const profileLabels = { email: 'Email', phone: 'Phone', currentLocation: 'Current location', address: 'Address',
    dob: 'Date of birth', gender: 'Gender', profileLink: 'Profile link', remarks: 'Profile remarks' };
type ScreeningQuestion = { group: string; description: string; question: string; choices: string[];
    mode: 'MLPLC' | 'MLPLC2' | 'DDL' | 'FIDB'; multiple: boolean; numeric: boolean };
type Operation = { operation: 'advance' | 'decision' | 'schedule' | 'reschedule' | 'profile' | 'screening-save' | 'screening-discard' }
    | { operation: 'rating'; code: string; rating: number };
const endpoint = 'candidate-workflow';
const labelClass = 'grid gap-1.5 text-sm font-medium';
const fieldClass = 'rbp-field w-full px-3! py-2!';

export function CandidateWorkflow({ route, csrf }: { route: string; csrf: string }) {
    const [id, setId] = useState('');
    const [panel, setPanel] = useState('');
    const [revision, setRevision] = useState(0);
    const [notice, setNotice] = useState('');
    const [scheduleTab, setScheduleTab] = useState(0);
    const { data, error } = useApi<{ rows: Row[]; ready?: Row[] }>(endpoint, { route }, revision);
    if (id) return <CandidateReview key={id} {...{ id, route, csrf, panel }} onBack={() => setId('')} onSaved={message => {
        setId('');
        setNotice(message);
        setRevision(current => current + 1);
    }} />;
    if (error) return <Notice error>{error}</Notice>;
    if (!data) return <Notice>Loading candidates…</Notice>;
    const open = (row: Row, next: string) => { setNotice(''); setPanel(next); setId(String(row.stId)); };
    if (route === 'interviewSchedulingAndCoordination') {
        const upcoming = scheduleTab === 0;
        return <div className="grid gap-4">
            {notice && <Notice>{notice}</Notice>}
            <Tabs labels={['Upcoming Interviews', 'Ready to Schedule']} selected={scheduleTab} onSelect={setScheduleTab}>
                <Table key={scheduleTab} columns={upcoming
                    ? { fullname: 'Candidate', jobTitle: 'Position', intDate: 'Date', intTime: 'Time' }
                    : { fullname: 'Candidate', roleInterest: 'Position' }}
                    rows={upcoming ? data.rows : data.ready ?? []}
                    rowAction={row => <Action action="view" label={upcoming ? 'Reschedule' : 'Schedule interview'}
                        onClick={() => open(row, 'interview')} />} />
            </Tabs>
        </div>;
    }
    return <>
        {notice && <Notice>{notice}</Notice>}
        <Table columns={route === 'applicantList' ?
            { fullname: 'Candidate', roleInterest: 'Position', hmFullname: 'Hiring manager', appliedDate: 'Applied on',
                source: 'Source', decisionName: 'Stage', statusVal: 'Status' } :
            { fullname: 'Candidate', jobTitle: 'Position', currentStage: 'Stage', intDate: 'Date', intTime: 'Time' }}
            rows={data.rows} rowAction={row => route === 'applicantList' ? <div className="flex justify-end gap-1">
                {row.decisionCode === 'NW' && <ApplicationAction icon="bi-pencil" label="Update candidate profile" onClick={() => open(row, 'profile')} />}
                <ApplicationAction icon="bi-list-check" label="Screening questions" onClick={() => open(row, 'screening')} />
                {Number(row.statusCode) === 1 && <ApplicationAction icon="bi-clipboard" label="Application summary" onClick={() => open(row, 'summary')} />}
                {row.decisionCode === 'CE_APPROVE' && <ApplicationAction icon="bi-star" label="Rate candidate" onClick={() => open(row, 'summary')} />}
                {row.decisionCode === 'SS_APPROVE' && <ApplicationAction icon="bi-calendar-check" label="Prepare assessment and interview" onClick={() => open(row, 'interview')} />}
            </div> : <Action disabled={row.canEdit !== true} action="save" label="Review candidate" onClick={() => open(row, '')} />} />
    </>;
}

function ApplicationAction({ icon, label, onClick }: { icon: string; label: string; onClick: () => void }) {
    return <button type="button" aria-label={label} title={label} onClick={onClick}
        className="rbp-action inline-flex size-9 shrink-0 items-center justify-center rounded-md border border-slate-300 bg-white text-pfcolor hover:bg-slate-50 focus-visible:ring-2 focus-visible:ring-pfcolor">
        <Icon name={icon} />
    </button>;
}

type ReviewProps = { id: string; route: string; csrf: string; panel: string; onBack: () => void; onSaved: (message: string) => void };
function CandidateReview(props: ReviewProps) {
    const { data, error } = useApi<Activity>(endpoint, { route: props.route, id: props.id, panel: props.panel });
    return <>
        <div className="mb-4! flex items-center justify-between">
            <h2 className="font-semibold text-pfcolor">{data ? display(data.candidate.fullname) : 'Candidate review'}</h2>
            <Action action="back" onClick={props.onBack} />
        </div>
        {error ? <Notice error>{error}</Notice> : data ?
            data.scorecard ? <Assessment {...props} data={data} /> :
                <CandidateActions {...props} data={data} /> : <Notice>Loading candidate…</Notice>}
    </>;
}

function CandidateActions({ data, id, route, csrf, panel, onBack, onSaved }: ReviewProps & { data: Activity }) {
    const [tab, setTab] = useState(panel === 'screening' ? 1 : panel === 'profile' ? 2 : 0);
    const [decision, setDecision] = useState('');
    const [savedRatings, setSavedRatings] = useState<Record<string, number>>({});
    const [rationale, setRationale] = useState('');
    const [remarks, setRemarks] = useState('');
    const [track, setTrack] = useState('');
    const [date, setDate] = useState(data.reschedule ? String(data.candidate.intDate ?? '').slice(0, 10) : '');
    const [time, setTime] = useState(() => data.reschedule ? String(data.times?.find(option =>
        String(option.txt) === String(data.candidate.intTime) || String(option.val) === String(data.candidate.intTime))?.val ?? '') : '');
    const [profile, setProfile] = useState(() => Object.fromEntries(Object.keys(profileLabels).map(key =>
        [key, String(data.profile?.[key] ?? (key === 'gender' ? '0' : ''))])));
    const [complete, setComplete] = useState(Number(data.profile?.status ?? data.candidate.statusCode) === 1);
    const [experience, setExperience] = useState<Row[]>(data.profileCollections?.[0] ?? []);
    const [credentials, setCredentials] = useState<Row[]>(data.profileCollections?.[1] ?? []);
    const [skills, setSkills] = useState<string[]>(data.profileCollections?.[2] ?? []);
    const [profileTab, setProfileTab] = useState(0);
    const [screening, setScreening] = useState<ScreeningState>(data);
    const [screeningAnswers, setScreeningAnswers] = useState<(string | string[])[]>(() =>
        (data.questions ?? []).map(question => question.choices.length ? [] : ''));
    const [pending, setPending] = useState<Operation>();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const rationales = data.decisions?.find(item => item.code === decision)?.rationales ?? [];
    const tracks = new Map(data.tracks?.map(row => [String(row.code), String(row.trackName)]));
    const confirmation = { advance: 'Move this candidate to the next stage?', decision: 'Record this candidate decision?',
        schedule: 'Schedule this interview?', reschedule: 'Save the new interview date and time?',
        profile: 'Save the candidate profile?', rating: 'Save this screening rating?',
        'screening-save': 'Finish screening questions?', 'screening-discard': 'Discard the saved screening answers?' };
    function prepare(operation: Operation) {
        setError('');
        setPending(operation);
    }
    async function save(sendApplicantEmail: boolean) {
        setBusy(true);
        setError('');
        try {
            const result = await api<{ screening?: ScreeningState; emailWarning?: string }>(endpoint, { route }, { csrf, body: { id, ...pending, decision, rationale, remarks, track, date, time, sendApplicantEmail,
                ...(pending?.operation === 'profile' ? { ...profile, complete, workExp: experience, licensAndCert: credentials, skills } : {}),
                ...(pending?.operation === 'screening-save' ? { screeningAnswers } : {}) } });
            if (pending?.operation === 'rating') {
                setSavedRatings(current => ({ ...current, [pending.code]: pending.rating }));
                setPending(undefined);
            } else if (pending?.operation === 'screening-save' || pending?.operation === 'screening-discard') {
                if (!result.screening) throw new Error('Reopen the candidate to check the screening status.');
                setScreening(result.screening);
                setScreeningAnswers((result.screening.questions ?? []).map(question => question.choices.length ? [] : ''));
                setPending(undefined);
            } else onSaved(withEmailWarning(pending?.operation === 'profile' ? 'Candidate profile saved.' : pending?.operation === 'schedule' ? 'Interview scheduled.' :
                pending?.operation === 'reschedule' ? 'Interview rescheduled.' :
                    pending?.operation === 'advance' ? 'Candidate moved to the next stage.' : 'Candidate decision saved.', result));
        } catch (failure) {
            setError(errorMessage(failure));
        } finally {
            setBusy(false);
        }
    }
    return <>
        <p className="mb-4! text-sm text-slate-600">{display(data.candidate.roleInterest ?? data.candidate.jobTitle)}</p>
        {data.interviewOutcome && <InterviewOutcome data={data} onAdvance={() => prepare({ operation: 'advance' })} />}
        {data.tracks ? <form className="grid gap-4" onSubmit={event => {
            event.preventDefault();
            prepare({ operation: data.reschedule ? 'reschedule' : 'schedule' });
        }}>
            {!data.reschedule && <>
                {!tracks.size && <Notice>No interview track is configured for this candidate.</Notice>}
                <label className={labelClass}>Interview track<SearchableSelect required className={fieldClass} value={track}
                    onChange={event => setTrack(event.target.value)}>
                    <option value="">Select interview track</option>
                    {[...tracks].map(([code, name]) => <option key={code} value={code}>{name}</option>)}
                </SearchableSelect></label>
                {track && <Table columns={{ stageName: 'Stage', type: 'Type', intrvr_fullname: 'Interviewer', duration: 'Minutes' }}
                    rows={data.tracks?.filter(row => String(row.code) === track) ?? []} />}
            </>}
            <label className={labelClass}>Interview date<input type="date" required className={fieldClass} value={date}
                onChange={event => setDate(event.target.value)} /></label>
            <label className={labelClass}>Interview time<SearchableSelect required className={fieldClass} value={time}
                onChange={event => setTime(event.target.value)}>
                <option value="">Select interview time</option>
                {data.times?.map(item => <option key={item.val} value={item.val}>{item.txt}</option>)}
            </SearchableSelect></label>
            <FormActions>
                <Action action="cancel" onClick={onBack} />
                <Action action="save" label={data.reschedule ? 'Reschedule interview' : 'Schedule interview'}
                    disabled={!data.reschedule && !tracks.size} submit />
            </FormActions>
        </form> : <Tabs labels={route === 'applicantList' ? ['Application summary', 'Screening questions', ...(data.profile ? ['Profile builder'] : [])] : ['Decision', 'Assessment results']}
            selected={tab} onSelect={setTab}>
            {tab === 2 ? <form className="grid gap-4 sm:grid-cols-2" onSubmit={event => {
                event.preventDefault();
                prepare({ operation: 'profile' });
            }}>
                <div className="grid gap-4 sm:col-span-2">
                <Tabs labels={['Personal information', 'Work experience', 'Licenses & certificates', 'Skills', 'Notes']} selected={profileTab} onSelect={setProfileTab}>
                {profileTab === 0 && <div className="grid gap-4 sm:grid-cols-2">{Object.entries(profileLabels).map(([key, label]) => <label key={key} className={labelClass}>{label}
                    {key === 'gender' ? <SearchableSelect className={fieldClass} value={profile[key]}
                        onChange={event => setProfile({ ...profile, [key]: event.target.value })}>
                        <option value="0">Select gender</option><option>Male</option><option>Female</option>
                    </SearchableSelect> : <input className={fieldClass} value={profile[key]}
                        type={key === 'dob' ? 'date' : key === 'email' ? 'email' : 'text'}
                        onChange={event => setProfile({ ...profile, [key]: event.target.value })} />}
                </label>)}</div>}
                {profileTab === 1 && <ProfileEntries title="Work experience" fields={{ company: 'Company', position: 'Position',
                    responsibilities: 'Responsibilities', from: 'From', to: 'To' }} items={experience} onChange={setExperience} />}
                {profileTab === 2 && <ProfileEntries title="Licenses & certificates" fields={{ title: 'Title', org: 'Issuing organization',
                    dateEarned: 'Date earned', dateExpiry: 'Expiry date' }} items={credentials} onChange={setCredentials} />}
                {profileTab === 3 && <ProfileEntries title="Skills" fields={{ skill: 'Skill' }} items={skills.map(skill => ({ skill }))}
                    onChange={items => setSkills(items.map(item => String(item.skill ?? '')))} />}
                {profileTab === 4 && <Table columns={{ num: 'Movement', decisionCode: 'Decision', remarks: 'Remarks',
                    sentBy: 'Updated by', system_date: 'Date' }} rows={data.notes ?? []} />}
                </Tabs></div>
                <label className="flex items-center gap-2"><input type="checkbox" checked={complete}
                    onChange={event => setComplete(event.target.checked)} />Save profile information as complete</label>
                <FormActions><Action action="save" label="Save profile" submit /></FormActions>
            </form> : tab === 1 ? (route === 'applicantList' ? <ScreeningQuestions data={screening} answers={screeningAnswers}
                onChange={setScreeningAnswers} prepare={prepare} /> :
                <Table columns={{ name: 'Criterion', type: 'Type', val: 'Result', interviewer: 'Interviewer' }} rows={data.feedback ?? []} />) :
                <form className="grid gap-4" onSubmit={event => { event.preventDefault(); prepare({ operation: 'decision' }); }}>
                    {data.overview && <dl className="grid gap-3 rounded-lg border border-slate-200 p-4! sm:grid-cols-2">
                        {Object.entries({ 'Hiring manager': display(data.candidate.hmFullname), 'Applied on': display(data.candidate.appliedDate),
                            'Contact response': data.overview.contact ? 'Reached' : 'No response recorded', 'Heat': display(data.overview.heat),
                            'Eligibility reasons': display(data.overview.remarks) }).map(([label, value]) =>
                            <div key={label}><dt className="text-sm text-slate-600">{label}</dt><dd>{value}</dd></div>)}
                    </dl>}
                    {!!data.ratings?.length && <section className="grid gap-3" aria-label="Screening ratings">
                        <div>
                            <h3 className="font-semibold">Screening ratings</h3>
                            <p className="text-sm text-slate-600">Rate each criterion from 1 to 5. A score of 0 is unrated.</p>
                        </div>
                        <div className="grid gap-3 lg:grid-cols-2">
                            {data.ratings.map(item => <RatingControl key={item.code} label={item.name}
                                value={savedRatings[item.code] ?? (Number(item.rate) || 0)}
                                onChange={rating => prepare({ operation: 'rating', code: String(item.code), rating })} />)}
                        </div>
                    </section>}
                    {data.decisions?.length ? <>
                        <label className={labelClass}>Decision<SearchableSelect required className={fieldClass} value={decision}
                            onChange={event => { setDecision(event.target.value); setRationale(''); }}>
                            <option value="">Select a decision</option>
                            {data.decisions.map(item => <option key={item.code} value={item.code}>{item.name}</option>)}
                        </SearchableSelect></label>
                        {!!rationales.length && <label className={labelClass}>Rationale<SearchableSelect required className={fieldClass}
                            value={rationale} onChange={event => setRationale(event.target.value)}>
                            <option value="">Select a rationale</option>
                            {rationales.map(item => <option key={item.id} value={item.id}>{item.val}</option>)}
                        </SearchableSelect></label>}
                        <label className={labelClass}>Remarks<textarea className={fieldClass} value={remarks}
                            onChange={event => setRemarks(event.target.value)} /></label>
                    </> : <Notice>No decision is available at this stage.</Notice>}
                    <FormActions>
                        {data.canAdvance && !data.interviewOutcome && <Action action="save" label="Move to next stage" onClick={() => prepare({ operation: 'advance' })} />}
                        {!!data.decisions?.length && <Action action="save" label="Record decision" submit />}
                    </FormActions>
                </form>}
        </Tabs>}
        {pending && <Confirm title={confirmation[pending.operation]} onCancel={() => setPending(undefined)} onSave={save}
            email={['schedule', 'reschedule'].includes(pending.operation)
                ? 'Confirming will email the interview date and time to the applicant.' : undefined}
            busy={busy} error={error} />}
    </>;
}

function InterviewOutcome({ data, onAdvance }: { data: Activity; onAdvance: () => void }) {
    const outcome = data.interviewOutcome!;
    const scores = new Map<string, { name: string; score: number }>();
    const auditLabels: Record<string, string> = { feedback_forImprove: 'For improvement', feedback_strength: 'Strength', note: 'Note' };
    const audit = (data.feedback ?? []).filter(row => Object.hasOwn(auditLabels, String(row.type)));
    for (const row of data.feedback ?? []) {
        if (row.type !== 'score' || row.val === null || row.val === '' || !Number.isFinite(Number(row.val))) continue;
        const code = String(row.code ?? '');
        if (!code) continue;
        const name = String(row.name || code);
        scores.set(code, { name, score: (scores.get(code)?.score ?? 0) + Number(row.val) });
    }
    const total = [...scores.values()].reduce((sum, entry) => sum + entry.score, 0);
    const maximum = Math.max(5, outcome.interviewerCount * 5, ...[...scores.values()].map(entry => entry.score));
    return <section className="mb-5! grid gap-4">
        <div className="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-slate-200 bg-slate-50 p-4!">
            <div>
                <h3 className="font-semibold text-pfcolor">{display(data.candidate.currentStage)}</h3>
                <p className="text-sm text-slate-600">{display(data.candidate.intDate)} · {display(data.candidate.intTime)}</p>
            </div>
            <div><p className="text-sm text-slate-600">Total score</p><p className="text-2xl font-semibold">{scores.size ? total : '—'}</p></div>
            <div className="grid gap-1 text-sm">
                <span className="font-semibold">{outcome.complete ? 'Completed' : 'Incomplete'}</span>
                {outcome.complete && outcome.lastStage ? <span>Last stage</span> : data.canAdvance
                    ? <Action action="save" label="Move to next stage" onClick={onAdvance} />
                    : <span className="text-slate-600">Waiting for stage completion</span>}
            </div>
        </div>
        <div className="grid gap-4 lg:grid-cols-2">
            <section className="grid content-start gap-3 rounded-xl border border-slate-200 p-4!">
                <h3 className="font-semibold">Score breakdown</h3>
                {scores.size ? <InterviewScoreChart scores={scores} maximum={maximum} />
                    : <p className="text-sm text-slate-600">No scores recorded yet.</p>}
            </section>
            <section className="grid content-start gap-3 rounded-xl border border-slate-200 p-4!">
                <h3 className="font-semibold">Audit trail</h3>
                {audit.length ? <ol className="grid max-h-80 gap-3 overflow-y-auto">
                    {audit.map((row, index) => <li key={index} className="rounded-lg bg-slate-50 p-3!">
                        <p className="text-xs font-semibold text-pfcolor">{auditLabels[String(row.type)]}</p>
                        <p className="whitespace-pre-wrap break-words text-sm">{String(row.val ?? '')}</p>
                        <p className="text-xs text-slate-600">{display(row.interviewer)} · {display(row.system_date)}</p>
                    </li>)}
                </ol> : <p className="text-sm text-slate-600">No feedback or notes recorded yet.</p>}
            </section>
        </div>
    </section>;
}

function InterviewScoreChart({ scores, maximum }: { scores: Map<string, { name: string; score: number }>; maximum: number }) {
    const step = Math.ceil(maximum / 5);
    const scale = Math.ceil(maximum / step) * step;
    const ticks = Array.from({ length: scale / step + 1 }, (_, index) => index * step);
    return <figure aria-label="Interview scores by criterion" className="min-w-0 overflow-x-auto pb-2!">
        <div className="relative pt-6! pl-9!" style={{ minWidth: scores.size * 78 + 36 }}>
            <div className="pointer-events-none absolute top-6 right-0 left-9 h-44" aria-hidden="true">
                {ticks.map(tick => <div key={tick} className="absolute inset-x-0 border-t border-slate-200"
                    style={{ bottom: `${tick / scale * 100}%` }}>
                    <span className="absolute right-full mr-2! -translate-y-1/2 text-xs tabular-nums text-slate-600">{tick}</span>
                </div>)}
            </div>
            <ul className="relative grid gap-2" style={{ gridTemplateColumns: `repeat(${scores.size}, minmax(0, 1fr))` }}>
                {[...scores].map(([code, { name, score }]) => <li key={code} className="min-w-0 text-center"
                    aria-label={`${name === code ? code : `${name} (${code})`}: ${score}`}>
                    <div className="flex h-44 items-end justify-center" aria-hidden="true">
                        <div className="relative w-2/3 max-w-12 rounded-t-md border-x border-t border-sky-700 bg-sky-200"
                            style={{ height: `max(1px, ${score / scale * 100}%)` }}>
                            <strong className="absolute bottom-full left-1/2 mb-1! -translate-x-1/2 text-xs tabular-nums text-slate-900">{score}</strong>
                        </div>
                    </div>
                    <p className="mt-2! break-words text-xs font-medium text-slate-700">{name === code ? code : `${name} (${code})`}</p>
                </li>)}
            </ul>
        </div>
    </figure>;
}

function RatingControl({ label, value, onChange }: { label: string; value: number; onChange: (value: number) => void }) {
    const button = 'inline-flex size-9 items-center justify-center rounded-md border border-slate-300 text-pfcolor hover:bg-sky-50 focus-visible:ring-2 focus-visible:ring-pfcolor disabled:opacity-40';
    return <fieldset className="grid gap-3 rounded-lg border border-slate-200 p-3!">
        <legend className="px-1! text-sm font-semibold">{label}</legend>
        <div className="flex flex-wrap items-center gap-1.5">
            <button type="button" className={button} aria-label={`Decrease ${label} rating`} disabled={value === 0}
                onClick={() => onChange(value - 1)}><Icon name="bi-dash-lg" /></button>
            {[1, 2, 3, 4, 5].map(score => <button key={score} type="button" aria-label={`Rate ${label} ${score} out of 5`}
                aria-pressed={value === score} className={`${button} ${value === score
                    ? 'border-pfcolor! bg-pfcolor! font-bold text-white!' : score < value ? 'bg-sky-50 font-semibold' : ''}`}
                onClick={() => { if (value !== score) onChange(score); }}>{score}</button>)}
            <button type="button" className={button} aria-label={`Increase ${label} rating`} disabled={value === 5}
                onClick={() => onChange(value + 1)}><Icon name="bi-plus-lg" /></button>
        </div>
        <p className="text-sm tabular-nums text-slate-600" aria-live="polite">{value ? `${value} / 5` : 'Unrated'}</p>
    </fieldset>;
}

function ScreeningQuestions({ data, answers, onChange, prepare }: {
    data: ScreeningState; answers: (string | string[])[]; onChange: (answers: (string | string[])[]) => void;
    prepare: (operation: Operation) => void;
}) {
    if (data.screeningSaved) return <section className="grid gap-4">
        <h3 className="font-semibold text-pfcolor">Saved screening answers</h3>
        {data.screeningResponses?.length ? <ol className="grid gap-3">
            {data.screeningResponses.map(({ group, question, answer }, index) =>
                <li key={index} className="grid gap-2 rounded-xl border border-slate-200 bg-white p-4!">
                    <p className="text-sm text-slate-600">{group}</p>
                    <h4 className="font-semibold text-slate-900">{question}</h4>
                    <div className="rounded-md bg-slate-50 px-3! py-2!">
                        <p className="mb-1! text-xs font-medium text-slate-600">Answer</p>
                        <p className="whitespace-pre-wrap break-words text-sm text-slate-900">{answer || 'No answer recorded.'}</p>
                    </div>
                </li>)}
        </ol> : <div className="whitespace-pre-wrap rounded-xl border border-slate-200 bg-slate-50 p-4!">
            {data.answers || 'No screening answers recorded.'}
        </div>}
        <FormActions><Action action="delete" label="Discard" onClick={() => prepare({ operation: 'screening-discard' })} /></FormActions>
    </section>;
    if (!data.questions?.length) return <Notice>No screening questions are configured for this position.</Notice>;
    const set = (index: number, value: string | string[]) => onChange(answers.map((answer, i) => i === index ? value : answer));
    return <div className="grid gap-4">
        {data.questions.map((question, index) => {
            const current = (answers[index] ?? []) as string[];
            return <fieldset key={index} className="grid gap-2 rounded-lg border border-slate-200 p-4!">
                <legend className="px-2! font-semibold">{question.group}</legend>
                {question.description && <p className="text-sm text-slate-600">{question.description}</p>}
                <label className={labelClass} htmlFor={`screening-${index}`}>{question.question}</label>
                {question.mode === 'MLPLC' || question.mode === 'MLPLC2' ? <div id={`screening-${index}`} role="group"
                    aria-label={question.question} className="grid gap-2">
                    {question.choices.map(choice => <label key={choice} className="flex items-center gap-2">
                        <input type={question.multiple ? 'checkbox' : 'radio'} name={`screening-choice-${index}`}
                            checked={current.includes(choice)} onChange={event => set(index, question.multiple
                                ? event.target.checked ? [...current, choice] : current.filter(value => value !== choice)
                                : [choice])} />{choice}
                    </label>)}
                </div> : question.mode === 'DDL' ? <SearchableSelect className={fieldClass} id={`screening-${index}`} value={current[0] ?? ''}
                    onChange={event => set(index, event.target.value ? [event.target.value] : [])}>
                    <option value="">Select an answer</option>{question.choices.map(choice => <option key={choice}>{choice}</option>)}
                </SearchableSelect> : <textarea className={fieldClass} id={`screening-${index}`} maxLength={4000}
                    inputMode={question.numeric ? 'numeric' : undefined} value={String(answers[index] ?? '')}
                    onChange={event => set(index, question.numeric ? event.target.value.replace(/\D/g, '') : event.target.value)} />}
            </fieldset>;
        })}
        <FormActions><Action action="save" label="Finish" onClick={() => prepare({ operation: 'screening-save' })} /></FormActions>
    </div>;
}

function ProfileEntries({ title, fields, items, onChange }: {
    title: string; fields: Record<string, string>; items: Row[]; onChange: (items: Row[]) => void;
}) {
    const [draft, setDraft] = useState<{ index: number; values: Row }>();
    if (!draft) return <Table summary={title} columns={fields} rows={items.map((item, index) => ({ ...item, entryIndex: index }))}
        action={<Action action="add" onClick={() => setDraft({ index: items.length, values: {} })} />}
        rowAction={row => <Action action="edit" onClick={() => {
            const index = Number(row.entryIndex);
            setDraft({ index, values: { ...items[index] } });
        }} />} />;
    const isNew = draft.index === items.length;
    const firstField = Object.keys(fields)[0];
    function saveEntry() {
        if (!draft || !String(draft.values[firstField] ?? '').trim()) return;
        onChange(isNew ? [...items, draft.values] : items.map((item, index) => index === draft.index ? draft.values : item));
        setDraft(undefined);
    }
    return <fieldset className="grid gap-3 rounded-lg border border-slate-200 p-3! sm:grid-cols-2"
        onKeyDown={event => {
            if (event.key === 'Enter' && event.target instanceof HTMLInputElement) {
                event.preventDefault();
                saveEntry();
            }
        }}>
        <legend className="px-2! font-semibold">{isNew ? 'Add entry' : 'Edit entry'} · {title}</legend>
        {Object.entries(fields).map(([key, label]) => {
            const date = ['from', 'to', 'dateEarned', 'dateExpiry'].includes(key);
            const value = String(draft.values[key] ?? '');
            return <label key={key} className={labelClass}>{label}
                <input className={fieldClass} type={date ? 'date' : 'text'} value={date ? value.slice(0, 10) : value}
                    onChange={event => setDraft({ ...draft, values: { ...draft.values, [key]: event.target.value } })} />
            </label>;
        })}
        <div className="sm:col-span-2"><FormActions>
            <Action action="cancel" onClick={() => setDraft(undefined)} />
            <Action action="save" label="Save entry" disabled={!String(draft.values[firstField] ?? '').trim()} onClick={saveEntry} />
            {!isNew && <Action action="delete" label="Remove" onClick={() => {
                onChange(items.filter((_, index) => index !== draft.index));
                setDraft(undefined);
            }} />}
        </FormActions></div>
    </fieldset>;
}

function Assessment({ data, id, route, csrf, onSaved }: ReviewProps & { data: Activity }) {
    const [tab, setTab] = useState(0);
    const [scores, setScores] = useState<Record<string, number>>({});
    const [fields, setFields] = useState({ note: '', strength: '', improve: '' });
    const [recommend, setRecommend] = useState(false);
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    function field(key: keyof typeof fields, label: string) {
        return <label className={labelClass}>{label}<textarea className={fieldClass} value={fields[key]}
            onChange={event => setFields({ ...fields, [key]: event.target.value })} /></label>;
    }
    async function save() {
        setBusy(true);
        try {
            await api(endpoint, { route }, { csrf, body: { id, operation: 'assessment', scores, ...fields, recommend: Number(recommend) } });
            onSaved('Interview assessment saved.');
        } catch (failure) {
            setError(errorMessage(failure));
        } finally {
            setBusy(false);
        }
    }
    return <>
        <p className="mb-4! text-sm text-slate-600">{display(data.candidate.currentStage)} · {display(data.candidate.intDate)} · {display(data.candidate.intTime)}</p>
        {data.hasResult && <Notice>An assessment has already been recorded for this interview.</Notice>}
        <Tabs labels={['Comments', 'Feedback', 'Scorecard', 'Profile Builder', 'Previous interview responses']} selected={tab} onSelect={setTab}>
            {tab === 0 ? field('note', 'Interview notes') : tab === 1 ? <div className="grid gap-3">
                {field('strength', 'Strengths')}{field('improve', 'Areas for improvement')}
            </div> : tab === 3 ? <InterviewProfile data={data} />
                : tab === 4 ? <PreviousInterviewResponses responses={data.previousResponses ?? []} />
                : <div className="grid gap-3">
                {data.scorecard?.map(item => <label className={labelClass} key={item.code}>{item.name}
                    <SearchableSelect className={fieldClass} value={scores[item.code] ?? ''} onChange={event => {
                        const value = Number(event.target.value);
                        setScores(current => {
                            const next = { ...current };
                            if (value) next[item.code] = value;
                            else delete next[item.code];
                            return next;
                        });
                    }}>
                        <option value="">Select score</option>{[1, 2, 3, 4, 5].map(score => <option key={score}>{score}</option>)}
                    </SearchableSelect>
                </label>)}
                {!data.scorecard?.length && <Notice>No scorecard is configured for this interview.</Notice>}
            </div>}
        </Tabs>
        {tab < 3 && <><label className="mt-3! flex items-center gap-2"><input type="checkbox" checked={recommend}
            onChange={event => setRecommend(event.target.checked)} />Recommend for hire</label>
        <FormActions><Action action="save" label="Save assessment" disabled={!Object.keys(scores).length}
            onClick={() => { setError(''); setConfirm(true); }} /></FormActions></>}
        {confirm && <Confirm title="Save this interview assessment?" onCancel={() => setConfirm(false)} onSave={save}
            busy={busy} error={error} />}
    </>;
}

function InterviewProfile({ data }: { data: Activity }) {
    const [tab, setTab] = useState(0);
    const [experience = [], credentials = [], skills = []] = data.profileCollections ?? [];
    if (!Object.keys(data.profile ?? {}).length && !experience.length && !credentials.length && !skills.length) {
        return <Notice>No candidate profile has been recorded.</Notice>;
    }
    return <Tabs label="Candidate profile" labels={['Personal information', 'Work experience', 'Licenses & certificates', 'Skills']}
        selected={tab} onSelect={setTab}>
        {tab === 0 ? <dl className="grid gap-3 sm:grid-cols-2">
            {Object.entries(profileLabels).map(([key, label]) => <div key={key}>
                <dt className="text-sm text-slate-600">{label}</dt>
                <dd className="whitespace-pre-wrap break-words">{display(data.profile?.[key])}</dd>
            </div>)}
        </dl> : tab === 1 ? <Table columns={{ company: 'Company', position: 'Position', responsibilities: 'Responsibilities',
            from: 'From', to: 'To' }} rows={experience} />
            : tab === 2 ? <Table columns={{ title: 'Title', org: 'Issuing organization',
                dateEarned: 'Date earned', dateExpiry: 'Expiry date' }} rows={credentials} />
                : <Table columns={{ skill: 'Skill' }} rows={skills.map(skill => ({ skill }))} />}
    </Tabs>;
}

function PreviousInterviewResponses({ responses }: { responses: InterviewResponse[] }) {
    if (!responses.length) return <Notice>No previous interview responses have been recorded.</Notice>;
    return <div className="grid gap-4">{responses.map(response => <section key={response.id}
        className="grid gap-3 rounded-xl border border-slate-200 p-4!">
        <header>
            <h3 className="font-semibold">{display(response.interviewer)}</h3>
            <p className="text-sm text-slate-600">{display(response.date)}</p>
        </header>
        <dl className="grid gap-3 sm:grid-cols-2">
            {Object.entries({ Notes: response.note, Strengths: response.strength,
                'Areas for improvement': response.improve, 'Recommended for hire': response.recommendation }).map(([label, value]) =>
                <div key={label}><dt className="text-sm text-slate-600">{label}</dt>
                    <dd className="whitespace-pre-wrap break-words">{display(value)}</dd></div>)}
        </dl>
        {!!response.scores.length && <Table columns={{ code: 'Code', criterion: 'Criterion', score: 'Score' }} rows={response.scores} />}
    </section>)}</div>;
}
