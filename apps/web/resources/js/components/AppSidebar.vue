<script setup lang="ts">
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavItem } from '@/types';
import { Link } from '@inertiajs/vue3';
import { Gauge, LayoutGrid, Radar, Sparkles } from 'lucide-vue-next';
import AppLogo from './AppLogo.vue';

// Sprint 04 — F-201: the sidebar is the product's, not the starter kit's. Two links into the shell
// and one into the findings feed; nothing that points at a framework repository or documentation.
const mainNavItems: NavItem[] = [
    {
        title: 'Command Center',
        href: '/os',
        icon: LayoutGrid,
    },
    {
        title: 'Market Radar',
        href: '/os/market-radar',
        icon: Radar,
    },
    {
        title: 'Insights',
        href: '/os/insights',
        icon: Sparkles,
    },
    {
        title: 'Scope & Progress',
        href: '/os/progress',
        icon: Gauge,
    },
];
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="route('dashboard')">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="mainNavItems" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
