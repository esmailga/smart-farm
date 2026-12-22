import { useEffect, useId, useLayoutEffect, useRef, useState, type ButtonHTMLAttributes, type InputHTMLAttributes, type PropsWithChildren, type ReactNode, type SelectHTMLAttributes, type TextareaHTMLAttributes } from 'react';
import { useTranslation } from '../lib/i18n';

type Variant = 'primary' | 'secondary' | 'danger' | 'ghost' | 'danger-ghost';

const variants: Record<Variant, string> = {
    primary: 'bg-green-700 text-white hover:bg-green-800',
    secondary: 'border border-stone-300 bg-white text-stone-800 hover:bg-stone-50',
    danger: 'bg-red-600 text-white hover:bg-red-700',
    ghost: 'text-stone-700 hover:bg-stone-100',
    'danger-ghost': 'text-red-700 hover:bg-red-50',
};

/** The look of a button, for links that act like one. */
export function buttonClass(variant: Variant = 'secondary'): string {
    return `inline-flex min-h-11 items-center justify-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 md:min-h-9 ${variants[variant]}`;
}

export function Button({ variant = 'secondary', className = '', ...props }: ButtonHTMLAttributes<HTMLButtonElement> & { variant?: Variant }) {
    return (
        <button
            type="button"
            {...props}
            className={`${buttonClass(variant)} ${className}`}
        />
    );
}

interface FieldProps {
    label: string;
    error?: string;
    hint?: ReactNode;
}

function FieldShell({ label, error, hint, id, children }: PropsWithChildren<FieldProps & { id: string }>) {
    return (
        <div>
            <label htmlFor={id} className="block text-sm font-medium text-stone-700">
                {label}
            </label>
            <div className="mt-1">{children}</div>
            {hint && !error && <p className="mt-1 text-xs text-stone-500">{hint}</p>}
            {error && (
                <p className="mt-1 text-sm text-red-600" role="alert">
                    {error}
                </p>
            )}
        </div>
    );
}

const inputClass = 'w-full rounded-md border border-stone-300 bg-white sf-tap px-3 py-1.5 text-sm focus:border-green-600 focus:outline-none focus:ring-1 focus:ring-green-600';

export function TextField({ label, error, hint, ...props }: FieldProps & InputHTMLAttributes<HTMLInputElement>) {
    const id = useId();
    return (
        <FieldShell label={label} error={error} hint={hint} id={id}>
            <input id={id} {...props} aria-invalid={!!error} className={`${inputClass} ${props.className ?? ''}`} />
        </FieldShell>
    );
}

export function TextArea({ label, error, hint, ...props }: FieldProps & TextareaHTMLAttributes<HTMLTextAreaElement>) {
    const id = useId();
    return (
        <FieldShell label={label} error={error} hint={hint} id={id}>
            <textarea id={id} rows={3} {...props} aria-invalid={!!error} className={inputClass} />
        </FieldShell>
    );
}

export function SelectField({ label, error, hint, children, ...props }: FieldProps & SelectHTMLAttributes<HTMLSelectElement>) {
    const id = useId();
    return (
        <FieldShell label={label} error={error} hint={hint} id={id}>
            <select id={id} {...props} aria-invalid={!!error} className={inputClass}>
                {children}
            </select>
        </FieldShell>
    );
}

export function Modal({ title, open, onClose, children, footer, wide = false }: PropsWithChildren<{ title: string; open: boolean; onClose: () => void; footer?: ReactNode; wide?: boolean }>) {
    const { t } = useTranslation();
    const ref = useRef<HTMLDialogElement>(null);

    useEffect(() => {
        const dialog = ref.current;
        if (!dialog) return;
        if (open && !dialog.open) dialog.showModal();
        if (!open && dialog.open) dialog.close();
    }, [open]);

    return (
        <dialog
            ref={ref}
            onCancel={(event) => {
                event.preventDefault();
                onClose();
            }}
            className={`m-auto w-[calc(100%-1rem)] ${wide ? 'max-w-2xl' : 'max-w-md'} rounded-xl border border-stone-200 p-0 shadow-xl backdrop:bg-stone-900/40`}
        >
            {open && (
                <div className="flex max-h-[92dvh] md:max-h-[85vh] flex-col">
                    <div className="flex items-center justify-between border-b border-stone-200 py-2 ps-5 pe-2">
                        <h2 className="text-base font-semibold">{title}</h2>
                        <button type="button" onClick={onClose} className="flex h-11 w-11 items-center justify-center rounded text-stone-500 hover:bg-stone-100 md:h-8 md:w-8" aria-label={t('common.close')}>
                            ✕
                        </button>
                    </div>
                    <div className="space-y-4 overflow-y-auto px-5 py-4">{children}</div>
                    {footer && <div className="flex flex-wrap justify-end gap-2 border-t border-stone-200 px-5 py-3">{footer}</div>}
                </div>
            )}
        </dialog>
    );
}

export function Alert({ tone = 'error', children }: PropsWithChildren<{ tone?: 'error' | 'info' | 'success' }>) {
    const tones = {
        error: 'border-red-200 bg-red-50 text-red-800',
        info: 'border-sky-200 bg-sky-50 text-sky-800',
        success: 'border-green-200 bg-green-50 text-green-800',
    };
    return (
        <div role={tone === 'error' ? 'alert' : 'status'} className={`rounded-md border px-3 py-2 text-sm ${tones[tone]}`}>
            {children}
        </div>
    );
}

/** Rounded chip used for a link or shortcut that belongs to one area: coloured by `--area`. */
export const areaChipClass = 'sf-chip inline-flex min-h-11 items-center gap-1.5 rounded-full px-3.5 text-sm font-medium transition md:min-h-8';

/** A file picker with its own button and text: the browser's own follow the browser's language, not the page's. */
export function FileField({ label, error, hint, files, multiple = false, capture, accept, onPick }: FieldProps & { files?: string; multiple?: boolean; capture?: 'environment'; accept: string; onPick: (files: FileList | null) => void }) {
    const { t } = useTranslation();
    const [name, setName] = useState('');
    const chosen = files ?? name;
    return (
        <div>
            <span className="block text-sm font-medium text-stone-700">{label}</span>
            <label className="mt-1 flex min-h-11 cursor-pointer items-center gap-3 rounded-md border border-dashed border-stone-300 px-3 py-2 text-sm focus-within:border-green-600 focus-within:ring-1 focus-within:ring-green-600 hover:border-green-600">
                <span className="shrink-0 rounded-md bg-stone-100 px-3 py-1 font-medium">{t('import.choose_file')}</span>
                <span className="truncate text-stone-600">{chosen ? <bdi>{chosen}</bdi> : t('import.no_file')}</span>
                <input
                    type="file"
                    className="sr-only"
                    accept={accept}
                    multiple={multiple}
                    capture={capture}
                    onChange={(e) => {
                        setName(Array.from(e.target.files ?? [], (f) => f.name).join(' · '));
                        onPick(e.target.files);
                    }}
                />
            </label>
            {hint && !error && <p className="mt-1 text-xs text-stone-500">{hint}</p>}
            {error && (
                <p className="mt-1 text-sm text-red-600" role="alert">
                    {error}
                </p>
            )}
        </div>
    );
}

/** A table that becomes one card per row on phones, each value beside its column's name. */
export function DataTable({ className = '', children }: PropsWithChildren<{ className?: string }>) {
    const ref = useRef<HTMLTableElement>(null);

    useLayoutEffect(() => {
        const table = ref.current;
        if (!table) return;
        const names = Array.from(table.tHead?.rows[0]?.cells ?? [], (cell) => cell.textContent?.trim() ?? '');
        for (const body of Array.from(table.tBodies)) {
            for (const row of Array.from(body.rows)) {
                Array.from(row.cells).forEach((cell, i) => cell.setAttribute('data-label', names[i] ?? ''));
            }
        }
    });

    return (
        <div className={`overflow-x-auto max-sm:overflow-visible sm:rounded-lg sm:border sm:border-stone-200 sm:bg-white ${className}`}>
            <table ref={ref} className="sf-cards w-full text-sm">
                {children}
            </table>
        </div>
    );
}
