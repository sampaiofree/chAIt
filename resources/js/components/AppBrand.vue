<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
defineProps<{ compact?: boolean }>();
const page = usePage<any>();
const brand = computed(
    () => page.props.brand ?? { name: 'chAIt', is_agency: false },
);
</script>

<template>
    <span
        class="app-brand"
        :class="{ compact, 'agency-brand': brand.is_agency }"
        role="img"
        :aria-label="brand.name"
    >
        <span class="sr-only">{{ brand.name }}</span>
        <template v-if="brand.is_agency">
            <img
                v-if="
                    compact
                        ? brand.favicon_url || brand.logo_url
                        : brand.logo_url
                "
                :src="
                    compact
                        ? brand.favicon_url || brand.logo_url
                        : brand.logo_url
                "
                alt=""
            />
            <span v-else class="agency-name" aria-hidden="true">{{
                compact ? brand.name.charAt(0).toUpperCase() : brand.name
            }}</span>
        </template>
        <img v-else-if="compact" :src="'/brand/symbol.png'" alt="" />
        <template v-else>
            <img :src="'/brand/logo.png'" alt="" />
            <img
                class="dark-lettering dark-lettering-start"
                :src="'/brand/logo.png'"
                alt=""
                aria-hidden="true"
            />
            <img
                class="dark-lettering dark-lettering-end"
                :src="'/brand/logo.png'"
                alt=""
                aria-hidden="true"
            />
        </template>
    </span>
</template>

<style scoped>
.app-brand {
    position: relative;
    display: inline-block;
    flex: none;
    width: 180px;
    max-width: 100%;
    line-height: 0;
}
.app-brand img {
    display: block;
    width: 100%;
    height: auto;
}
.app-brand.compact {
    width: 44px;
}
.agency-brand img {
    max-height: 64px;
    object-fit: contain;
}
.agency-name {
    display: block;
    line-height: 1.3;
    font-size: 20px;
    font-weight: 700;
    color: var(--foreground);
    overflow-wrap: anywhere;
}
.dark-lettering {
    display: none !important;
    position: absolute;
    inset: 0;
    filter: brightness(0) invert(1);
}
:global(html.dark .app-brand .dark-lettering) {
    display: block !important;
}
.dark-lettering-start {
    clip-path: inset(0 38% 0 36%);
}
.dark-lettering-end {
    clip-path: inset(0 0 0 84%);
}
</style>
