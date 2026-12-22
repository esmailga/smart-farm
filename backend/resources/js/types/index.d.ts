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

export interface FarmPageLink {
    key: 'map' | 'harvests' | 'fruit' | 'cases' | 'weather' | 'imagery' | 'analytics';
    area: string;
    url: string;
}

/** The farm's pages this person may open, and which one is open now. */
export interface FarmNav {
    name: string;
    links: FarmPageLink[];
    active: FarmPageLink['key'] | null;
    area: string | null;
}

export type TranslationTree = { [key: string]: string | TranslationTree };

export interface SharedProps {
    locale: string;
    dir: Direction;
    locales: LocaleOption[];
    translations: TranslationTree;
    auth: { user: AuthUser | null };
    farmBilling?: FarmBilling | null;
    /** One colour per area of the farm's work, shared with the panels. */
    areaColors: Record<string, string>;
    farmNav?: FarmNav | null;
    [key: string]: unknown;
}
