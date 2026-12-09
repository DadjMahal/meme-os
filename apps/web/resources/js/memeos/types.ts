// Mirrors contracts/ui/v1 (response.schema.json, WIDGETS.md, resources.json). Change the contract first.
export type Source = 'mock' | 'partial' | 'live';
export type Kind = 'onchain_fact' | 'provider_estimate' | 'derived_metric' | 'ai_interpretation' | 'paper_simulation' | 'system';
export type WidgetType = 'stat_tiles' | 'table' | 'line' | 'bars' | 'list' | 'kv';

export interface ResourceMeta {
    resource: string;
    widget: WidgetType;
    source: Source;
    kind: Kind;
    as_of: string | null;
    confidence: number | null;
    notes: string | null;
    /** ADR-0016: real / synthetic / mixed. */
    origin: 'real' | 'synthetic' | 'mixed';
}
export interface ResourceEnvelope<T = unknown> {
    data: T;
    meta: ResourceMeta;
}

export interface Progress {
    total: number;
    mock: number;
    partial: number;
    live: number;
}
export interface WidgetDef {
    title: string;
    resource: string;
    span: number;
    path: string;
    widget: WidgetType;
    kind: Kind;
    status: Source;
    phase: number;
    task: string | null;
}
export interface SectionDef {
    key: string;
    title: string;
    widgets: WidgetDef[];
    progress: Progress;
}
export interface Registry {
    sections: SectionDef[];
    totals: Progress;
    phases: Record<string, string>;
    environment: 'paper';
    live_execution_enabled: boolean;
}

export interface TilesData {
    tiles: { label: string; value: string | null; unit: string | null; state: 'ok' | 'warn' | 'bad' | 'unknown'; hint: string | null }[];
}
export interface TableData {
    columns: { key: string; label: string; align: 'left' | 'right' }[];
    rows: Record<string, string | null>[];
}
export interface LineData {
    x_label: string;
    y_label: string;
    series: { name: string; points: [number, number][] }[];
}
export interface BarsData {
    x_label: string;
    y_label: string;
    bars: { label: string; value: number | null; note: string | null }[];
}
export interface ListData {
    items: { title: string; body: string | null; tag: string | null; severity: 'info' | 'warn' | 'bad'; at: string | null }[];
}
export interface KvData {
    pairs: { k: string; v: string | null }[];
}

export const KIND_LABEL: Record<Kind, string> = {
    onchain_fact: 'on-chain fact',
    provider_estimate: 'provider estimate',
    derived_metric: 'computed metric',
    ai_interpretation: 'AI interpretation',
    paper_simulation: 'paper simulation',
    system: 'system',
};
export const SERIES_COLORS = ['#58a6ff', '#3fb950', '#d29922', '#f778ba', '#a371f7'];
