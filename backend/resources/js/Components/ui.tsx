import { useEffect, useId, useRef, type ButtonHTMLAttributes, type InputHTMLAttributes, type PropsWithChildren, type ReactNode, type SelectHTMLAttributes, type TextareaHTMLAttributes } from 'react';
import { useTranslation } from '../lib/i18n';

type Variant = 'primary' | 'secondary' | 'danger' | 'ghost' | 'danger-ghost';

const variants: Record<Variant, string> = {
    primary: 'bg-green-700 text-white hover:bg-green-800',
    secondary: 'border border-stone-300 bg-white text-stone-800 hover:bg-stone-50',
    danger: 'bg-red-600 text-white hover:bg-red-700',
    ghost: 'text-stone-700 hover:bg-stone-100',
    'danger-ghost': 'text-red-700 hover:bg-red-50',
};

export function Button({ variant = 'secondary', className = '', ...props }: ButtonHTMLAttributes<HTMLButtonElement> & { variant?: Variant }) {
    return (
        <button
            type="button"
            {...props}
            className={`inline-flex items-center justify-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 ${variants[variant]} ${className}`}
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

const inputClass = 'w-full rounded-md border border-stone-300 bg-white px-3 py-1.5 text-sm focus:border-green-600 focus:outline-none focus:ring-1 focus:ring-green-600';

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
            className={`m-auto w-full ${wide ? 'max-w-2xl' : 'max-w-md'} rounded-xl border border-stone-200 p-0 shadow-xl backdrop:bg-stone-900/40`}
        >
            {open && (
                <div className="flex max-h-[85vh] flex-col">
                    <div className="flex items-center justify-between border-b border-stone-200 px-5 py-3">
                        <h2 className="text-base font-semibold">{title}</h2>
                        <button type="button" onClick={onClose} className="rounded p-1 text-stone-500 hover:bg-stone-100" aria-label={t('common.close')}>
                            ✕
                        </button>
                    </div>
                    <div className="space-y-4 overflow-y-auto px-5 py-4">{children}</div>
                    {footer && <div className="flex justify-end gap-2 border-t border-stone-200 px-5 py-3">{footer}</div>}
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
