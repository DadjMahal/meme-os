// Where a registry resource is served. The registry sent by the server is the source of truth; the table
// below is only a fallback so a screen still asks for something sensible if the registry has no such widget.
import type { Registry } from '../types';

const FALLBACK: Record<string, string> = {
    'system.pulse': '/system/pulse',
    'system.services': '/system/services',
    'market.pulse': '/market/pulse',
    'market.tape': '/market/tape',
    'candidates.new': '/market/candidates',
    'candidates.pipeline': '/candidates/pipeline',
    'risk.alerts': '/risk/alerts',
    'performance.summary': '/performance/summary',
    'market.tokens': '/market/tokens',
    'market.new_pools': '/market/pools/new',
    'market.liquidity_changes': '/market/liquidity-changes',
    'wallets.ranking': '/wallets',
    'wallets.profile': '/wallets/{id}/profile',
    'wallets.equity_curve': '/wallets/{id}/equity-curve',
    'wallets.hold_time_hist': '/wallets/{id}/hold-times',
    'tokens.dossier': '/tokens/{id}/dossier',
    'tokens.subscores': '/tokens/{id}/subscores',
    'tokens.timeline': '/tokens/{id}/timeline',
    'fraud.clusters': '/fraud/clusters',
    'fraud.cases': '/fraud/cases',
    'simulations.runs': '/simulations',
    'simulations.latency_curve': '/simulations/{id}/latency-curve',
    'simulations.comparison': '/simulations/{id}/comparison',
    'budget.ladder': '/budget/ladder',
    'budget.return_chart': '/budget/return-chart',
    'budget.cost_breakdown': '/budget/cost-breakdown',
    'strategies.list': '/strategies',
    'strategies.experiments': '/strategies/experiments',
    'ai.models': '/ai/models',
    'ai.task_routes': '/ai/task-routes',
    'ai.usage': '/ai/usage',
    'projects.list': '/projects',
    'projects.launch_checklist': '/projects/{id}/launch-checklist',
    'ops.audit_log': '/ops/audit-log',
    'ops.kill_switch': '/ops/kill-switch',
    'analytics.jobs': '/analytics/jobs',
    'analytics.runs': '/analytics/runs',
    'analytics.insights': '/analytics/insights',
    'analytics.budgets': '/analytics/budgets',
};

/** Detail resources carry a `{param}` in the path. Fixtures ignore it; live endpoints will not. Same fallback as resolvePath in api.ts. */
export const DEMO_ID = 'demo';

export function resourcePath(registry: Registry | null | undefined, resource: string, id: string = DEMO_ID): string {
    let path: string | null = null;
    for (const section of registry?.sections ?? []) {
        for (const widget of section.widgets) {
            if (widget.resource === resource) path = widget.path;
        }
    }
    return (path ?? FALLBACK[resource] ?? `/${resource.replace('.', '/')}`).replace(/\{\w+\}/g, encodeURIComponent(id));
}
