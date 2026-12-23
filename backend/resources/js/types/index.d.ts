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

/** All the person's farms and their organizations' panels, on pages that belong to no farm. */
export interface HomeNav {
    farms: { id: string; name: string; links: FarmPageLink[] }[];
    organizations: { id: string; name: string; url: string }[];
}

export type TranslationTree = { [key: string]: string | TranslationTree };

export interface SharedProps {
    locale: string;
    dir: Direction;
    /** Of the open farm, or the person's own: the day dates go by. */
    timezone: string;
    locales: LocaleOption[];
    translations: TranslationTree;
    auth: { user: AuthUser | null };
    farmBilling?: FarmBilling | null;
    /** One colour per area of the farm's work, shared with the panels. */
    areaColors: Record<string, string>;
    farmNav?: FarmNav | null;
    homeNav?: HomeNav | null;
    [key: string]: unknown;
}
