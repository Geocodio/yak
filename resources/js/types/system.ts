/** Mirrors the props SystemController passes to `System/Index`. */
export type SystemPageProps = {
    telemetryBase: string;
    /** The package page shown, by the package's own path (`p/system`, `explore/traces`, `traces/<id>`). */
    path: string;
};

export type AwakeSlots = {
    total: number;
    used: number;
    perPersonCap: number;
    people: { name: string; initials: string; awake: number }[];
};
