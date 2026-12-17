export type Direction = 'rtl' | 'ltr';

export interface LocaleOption {
    code: string;
    name: string;
    dir: Direction;
}

export interface AuthUser {
    id: string;
    name: string;
    email: string;
    is_platform_admin: boolean;
}

export interface FarmBilling {
    state: 'trial' | 'grace' | 'expired' | 'pending';
    message: string;
    read_only: boolean;
    url: string | null;
    action: string;
}

export type TranslationTree = { [key: string]: string | TranslationTree };

export interface SharedProps {
    locale: string;
    dir: Direction;
    locales: LocaleOption[];
    translations: TranslationTree;
    auth: { user: AuthUser | null };
    farmBilling?: FarmBilling | null;
    [key: string]: unknown;
}
