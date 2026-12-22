export interface Labelled {
    value: string;
    label: string;
}

export interface CaseRow {
    id: string;
    reference: string;
    status: Labelled;
    severity: Labelled;
    urgent: boolean;
    opened_at: string;
    place: string | null;
    plant_count: number;
    crop: { code: string | null; name: string; image_url: string | null } | null;
    diagnoses: string[];
    url: string;
}

export interface CaseSymptom {
    id: string;
    name: string;
    part: string | null;
}

export interface CasePhoto {
    id: string;
    url: string;
}

export interface CaseDetail extends CaseRow {
    target: 'plants' | 'area';
    priority: Labelled;
    source: string;
    description: string | null;
    opened_by: { name: string } | null;
    doctor: { name: string } | null;
    outcome: string | null;
    closing_note: string | null;
    closed_at: string | null;
    plants: { id: string; tag_code: string; url: string }[];
    /** Crops that grow in mats: stems the problem was seen on, as "tag · Stem 2 · Mother". */
    stems?: string[];
    reported_symptoms: CaseSymptom[];
    reported_photos: CasePhoto[];
    examinations: {
        id: string;
        examined_on: string;
        severity: string;
        percent_affected: number | null;
        notes: string | null;
        by: { name: string } | null;
        symptoms: CaseSymptom[];
        photos: CasePhoto[];
    }[];
    diagnosis_list: {
        id: string;
        condition: string;
        status: Labelled;
        confidence: string;
        notes: string | null;
        by: { name: string } | null;
        at: string | null;
    }[];
    lab_samples: {
        id: string;
        sample_type: string;
        collected_on: string;
        lab_name: string | null;
        result_on: string | null;
        result: string | null;
    }[];
}

/** One category of the field history around a case (fertilizer, irrigation, tasks...). */
export interface HistoryCategory {
    key: string;
    label: string;
    empty: string;
    count: number;
    entries: {
        /** 'plan' and 'equipment' describe the present, so they have no date. */
        kind?: 'plan' | 'equipment';
        date: string;
        title: string;
        details: string[];
        area?: string | null;
        by?: string | null;
        body?: string | null;
        warning?: boolean;
        applications?: { date: string; products: string }[];
    }[];
}

export interface SymptomGroup {
    part: string;
    symptoms: { id: string; name: string; likely: boolean }[];
}

export interface FarmRef {
    id: string;
    name: string;
    map_url: string;
    cases_url: string;
}
