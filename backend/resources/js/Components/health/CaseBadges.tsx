import { useTranslation } from '../../lib/i18n';
import type { Labelled } from '../../types/health';

const STATUS: Record<string, string> = {
    open: 'bg-red-100 text-red-800',
    diagnosing: 'bg-amber-100 text-amber-800',
    treating: 'bg-sky-100 text-sky-800',
    monitoring: 'bg-green-100 text-green-800',
    closed: 'bg-stone-100 text-stone-600',
};

const SEVERITY: Record<string, string> = {
    low: 'bg-stone-100 text-stone-700',
    moderate: 'bg-amber-100 text-amber-800',
    severe: 'bg-red-100 text-red-800',
    critical: 'bg-red-600 text-white',
};

export function StatusBadge({ status }: { status: Labelled }) {
    return <span className={`inline-flex rounded-full px-2 py-0.5 text-xs font-medium ${STATUS[status.value] ?? STATUS.closed}`}>{status.label}</span>;
}

export function SeverityBadge({ severity }: { severity: Labelled }) {
    const { t } = useTranslation();
    return (
        <span className={`inline-flex rounded-full px-2 py-0.5 text-xs font-medium ${SEVERITY[severity.value] ?? SEVERITY.low}`}>
            {t('cases.severity_value', { severity: severity.label })}
        </span>
    );
}

export function UrgentBadge() {
    const { t } = useTranslation();
    return <span className="inline-flex rounded-full bg-red-600 px-2 py-0.5 text-xs font-medium text-white">{t('cases.urgent')}</span>;
}
