import { useState, type PropsWithChildren, type ReactNode } from 'react';
import { formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import { Button, DataTable as Table } from '../ui';

export function Card({ title, note, children, aside }: PropsWithChildren<{ title: string; note?: ReactNode; aside?: ReactNode }>) {
    return (
        <section className="rounded-lg border border-stone-200 bg-white p-4 sm:p-5">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <h2 className="font-semibold">{title}</h2>
                {aside}
            </div>
            {note && <p className="mt-1 text-sm text-stone-600">{note}</p>}
            <div className="mt-4">{children}</div>
        </section>
    );
}

export interface Column<R> {
    label: string;
    cell: (row: R) => ReactNode;
}

/** Rows shown before asking for the rest: long tables are endless on a phone. */
const FIRST_ROWS = 10;

/** A table from a list of columns; the shared table turns each row into a card on phones. */
export function DataTable<R>({ columns, rows, rowKey }: { columns: Column<R>[]; rows: R[]; rowKey: (row: R, index: number) => string }) {
    const { t, locale } = useTranslation();
    const [all, setAll] = useState(false);
    // One or two more rows are shown rather than hidden behind a button.
    const cut = !all && rows.length > FIRST_ROWS + 2;
    return (
        <>
        <Table>
            <thead className="bg-stone-50 text-stone-500">
                <tr>
                    {columns.map((c) => (
                        <th key={c.label} className="px-3 py-2 text-start font-medium">
                            {c.label}
                        </th>
                    ))}
                </tr>
            </thead>
            <tbody className="divide-y divide-stone-100">
                {(cut ? rows.slice(0, FIRST_ROWS) : rows).map((row, i) => (
                    <tr key={rowKey(row, i)}>
                        {columns.map((c) => (
                            <td key={c.label} className="px-3 py-2 tabular-nums">
                                {c.cell(row)}
                            </td>
                        ))}
                    </tr>
                ))}
            </tbody>
        </Table>
        {cut && (
            <Button className="mt-3" onClick={() => setAll(true)}>
                {t('analytics.show_all', { count: formatNumber(rows.length, locale) })}
            </Button>
        )}
        </>
    );
}
