<template>
  <v-defaults-provider :defaults="adminDefaults" :disabled="!isAdmin">
  <v-navigation-drawer
    :rail="rail"
    :model-value="true"
    rail-width="64"
    :width="isAdmin ? 288 : 260"
    permanent
    class="app-drawer"
  >
    <div class="app-drawer__header" :class="{ 'app-drawer__header--rail': rail }">
      <div class="app-drawer__brand">
        <v-avatar color="admin-primary" rounded="lg" :size="isAdmin ? 40 : 36" class="app-drawer__brand-icon">
          <v-icon icon="mdi-scale-balance" size="18" />
        </v-avatar>
        <Transition name="fade-slide">
          <div v-if="!rail"><p class="app-drawer__brand-title">e-Law</p><p v-if="isAdmin" class="app-drawer__brand-caption">ระบบจัดการข้อมูลกฎหมาย</p></div>
        </Transition>
      </div>
      <v-btn
        :icon="rail ? 'mdi-chevron-right' : 'mdi-chevron-left'"
        variant="text"
        size="small"
        class="flex-shrink-0"
        @click="rail = !rail"
      />
    </div>

    <v-list nav density="comfortable" class="pt-2 app-drawer__nav">
      <template v-for="group in resolvedNavGroups" :key="group.label">
        <v-list-subheader v-if="!rail" class="text-caption font-weight-bold">
          {{ group.label }}
        </v-list-subheader>
        <v-divider v-else class="my-1 mx-2" />
        <template v-for="(item, index) in group.items" :key="item.label">
          <v-list-subheader
            v-if="showSectionHeader(item, index, group.items)"
            class="app-drawer__section text-caption"
          >
            {{ item.section }}
          </v-list-subheader>
          <v-list-item
            :aria-label="item.label"
            :prepend-icon="item.icon"
            :title="item.label"
            :active="isActive(item)"
            color="admin-primary"
            rounded="lg"
            @click="item.to ? router.push(item.to) : undefined"
          >
            <template v-if="isAdmin && !rail && isActive(item)" #append><v-icon icon="mdi-chevron-right" size="18" /></template>
          </v-list-item>
        </template>
      </template>
    </v-list>

    <template #append>
      <v-divider />
      <div class="app-drawer__user" :class="{ 'app-drawer__user--rail': rail }">
        <v-badge dot :color="auth.isAuthenticated ? 'success' : 'grey'" location="bottom end" offset-x="2" offset-y="2">
          <v-avatar color="secondary" size="36" class="flex-shrink-0">
            <span class="text-caption font-weight-bold">{{ userInitials }}</span>
          </v-avatar>
        </v-badge>
        <Transition name="fade-slide">
          <div v-if="!rail" class="min-width-0 flex-1">
            <template v-if="auth.isAuthenticated">
              <p class="text-body-2 font-weight-bold mb-0 text-truncate" data-testid="shell-user-name">{{ auth.user?.name }}</p>
              <p class="text-caption text-medium-emphasis mb-0 text-truncate" data-testid="shell-user-role">{{ auth.roleLabel }}</p>
            </template>
            <router-link v-else to="/login" class="text-body-2 font-weight-bold" data-testid="shell-login-link">
              เข้าสู่ระบบ
            </router-link>
          </div>
        </Transition>
        <v-btn
          v-if="!rail && auth.isAuthenticated"
          icon="mdi-logout"
          variant="text"
          size="small"
          class="flex-shrink-0"
          title="ออกจากระบบ"
          data-testid="shell-logout"
          @click="logout"
        />
      </div>
    </template>
  </v-navigation-drawer>

  <v-main class="app-shell__main" :class="{ 'app-shell__main--full-height': fullHeight, 'app-shell__main--workflow-form': isWorkflowForm }">
    <div class="app-shell__topbar">
      <v-breadcrumbs
        v-if="breadcrumbs.length"
        :items="breadcrumbs"
        density="compact"
        class="app-shell__breadcrumbs pa-0"
      >
        <template #title="{ item, index }">
          <v-tooltip :text="item.title" location="bottom" open-delay="400">
            <template #activator="{ props: tip }">
              <span v-bind="tip" class="app-shell__breadcrumb-text">{{ item.title }}</span>
            </template>
          </v-tooltip>
        </template>
      </v-breadcrumbs>
      <div class="app-shell__topbar-right">
        <slot name="actions" />
        <ActiveUnitMenu />
        <v-btn v-if="showBell" icon="mdi-bell-outline" variant="text" size="small" disabled title="ยังไม่มีระบบแจ้งเตือนในแอป" aria-label="ยังไม่มีระบบแจ้งเตือนในแอป" />
      </div>
    </div>

    <div v-if="title" class="app-shell__page-title">
      <div class="min-width-0">
        <h1 class="text-h6 font-weight-black mb-0">{{ title }}</h1>
        <p v-if="subtitle" class="text-body-2 text-medium-emphasis mb-0">{{ subtitle }}</p>
      </div>
      <div v-if="$slots['title-actions']" class="flex-shrink-0">
        <slot name="title-actions" />
      </div>
    </div>

    <div v-if="$slots.banner" class="px-6 pt-2">
      <slot name="banner" />
    </div>

    <v-container
      fluid
      class="app-shell__content pa-4 pt-4"
      :class="{ 'app-shell__content--full-height': fullHeight }"
    >
      <slot />
    </v-container>
  </v-main>
  </v-defaults-provider>
</template>

<script setup lang="ts">
import { ref, computed, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import ActiveUnitMenu from './ActiveUnitMenu.vue';
import { useAuthStore } from '../../stores/authStore';
import { confirmLogout } from '../../utils/confirmLogout';

const RAIL_KEY = 'lawspace.nav.rail';

interface NavItem { label: string; icon: string; to?: string; exact?: boolean; section?: string; }
interface NavGroup { label: string; items: NavItem[]; }

const props = defineProps<{
  breadcrumbs: (string | { title: string; to?: string; disabled?: boolean })[];
  title: string;
  subtitle?: string;
  navGroups?: NavGroup[];
  fullHeight?: boolean;
  showBell?: boolean;
  // legacy props kept for compat   no longer affect layout
  hideTopBar?: boolean;
  showTopBar?: boolean;
}>();

const router = useRouter();
const route = useRoute();
const auth = useAuthStore();

async function logout(): Promise<void> {
  if (await confirmLogout()) await auth.logout();
}
const isAdmin = computed(() => /^\/(admin|documents)(\/|$)/.test(route.path));
const isWorkflowForm = computed(() => /^\/documents\/[^/]+\/(law-info|permissions|relations|esign)(\/|$)/.test(route.path));
const adminDefaults = {
  VBtn: { rounded: 'lg', height: 40, class: 'text-none' },
  VCard: { rounded: 'lg' },
  VTextField: { density: 'compact', rounded: 'sm' },
  VSelect: { density: 'compact', rounded: 'sm' },
  VAutocomplete: { density: 'compact', rounded: 'sm' },
  VCombobox: { density: 'compact', rounded: 'sm' },
  VTextarea: { density: 'compact', rounded: 'sm' },
  VSwitch: { inset: true, color: 'success' },
};

const userInitials = computed(() => {
  const name = auth.user?.name?.trim();
  if (!name) return '?';
  const parts = name.split(/\s+/);
  const chars = parts.length > 1 ? [parts[0], parts[parts.length - 1]].map((p) => Array.from(p)[0]) : Array.from(name).slice(0, 2);
  return chars.join('').toUpperCase();
});
const rail = ref(localStorage.getItem(RAIL_KEY) === '1');
watch(rail, (v) => localStorage.setItem(RAIL_KEY, v ? '1' : '0'));

const defaultNavGroups: NavGroup[] = [
  {
    label: 'เมนูหลัก',
    items: [
      { label: 'หน้าแรก', icon: 'mdi-home-outline', to: '/admin' },
      { label: 'แดชบอร์ด', icon: 'mdi-chart-box-outline', to: '/admin/executive-dashboard' },
      { label: 'จัดการตัวบทกฎหมาย', icon: 'mdi-file-document-multiple-outline', to: '/admin/laws' },
    ],
  },
  {
    label: 'การจัดการข้อมูล',
    items: [
      { label: 'การนำเข้าข้อมูล', icon: 'mdi-cloud-upload-outline', to: '/admin/upload' },
      { label: 'คิวตรวจสอบ OCR', icon: 'mdi-eye-check-outline', to: '/admin/ocr-queue' },
      { label: 'ติดตามกำกับดูแล', icon: 'mdi-bell-ring-outline', to: '/admin/oversight' },
      { label: 'ข้อความแจ้งเตือน', icon: 'mdi-email-edit-outline', to: '/admin/oversight-mail' },
      { label: 'ความสัมพันธ์กฎหมาย', icon: 'mdi-graph-outline', to: '/admin/relations' },
      { label: 'แสดงความสัมพันธ์', icon: 'mdi-file-tree-outline', to: '/admin/show-relations' },
    ],
  },
  {
    label: 'ข้อคิดเห็นและการสอบถาม',
    items: [
      { label: 'จัดการความคิดเห็น', icon: 'mdi-comment-text-outline', to: '/admin/comments' },
    ],
  },
  {
    label: 'ผู้ใช้และสิทธิ์',
    items: [
      { label: 'จัดการหน่วยงาน', icon: 'mdi-account-multiple-outline', to: '/admin/units' },
      { label: 'จัดการผู้ใช้', icon: 'mdi-account-cog-outline', to: '/admin/users' },
      { label: 'ประวัติการใช้งาน', icon: 'mdi-clipboard-text-clock-outline', to: '/admin/audit-logs' },
    ],
  },
  {
    label: 'จัดการข้อมูลระบบ (META DATA)',
    items: [
      { label: 'ประเภทเอกสาร', icon: 'mdi-file-document-outline', to: '/admin/master/law-types', section: 'ข้อมูลเอกสาร' },
      { label: 'หมวดเอกสาร', icon: 'mdi-folder-outline', to: '/admin/master/categories', section: 'ข้อมูลเอกสาร' },
      { label: 'โครงสร้างกฎหมาย', icon: 'mdi-file-tree', to: '/admin/master/legal-structures', section: 'โครงสร้างและความสัมพันธ์' },
      { label: 'สถานะการเปลี่ยนแปลง', icon: 'mdi-history', to: '/admin/master/change-status', section: 'สถานะกฎหมาย' },
      { label: 'สถานะการบังคับใช้', icon: 'mdi-shield-check-outline', to: '/admin/master/enforcement-status', section: 'สถานะกฎหมาย' },
    ],
  },
  {
    label: 'ตั้งค่า & ผู้ใช้งาน',
    items: [
      { label: 'ตั้งค่า', icon: 'mdi-cog-outline' },
    ],
  },
  {
    label: 'ลิงก์ด่วน',
    items: [
      { label: 'กลับหน้าหลัก', icon: 'mdi-home-circle-outline', to: '/' },
    ],
  },
];

const resolvedNavGroups = computed(() => (props.navGroups ?? defaultNavGroups).map((group) => ({
  ...group,
  items: group.items.filter((item) => (!['/admin/units', '/admin/users'].includes(item.to ?? '') || auth.canManageUnits) && (item.to !== '/admin/audit-logs' || auth.canViewAudit) && (item.to !== '/admin/executive-dashboard' || auth.canViewExecutive)),
})).filter(group => group.items.length > 0));

function isActive(item: NavItem): boolean {
  if (!item.to) return false;
  if (item.exact) return route.path === item.to;
  if (item.to === '/admin') return route.path === item.to;
  return route.path === item.to || route.path.startsWith(`${item.to}/`);
}

function showSectionHeader(item: NavItem, index: number, items: NavItem[]): boolean {
  if (rail.value || !item.section) return false;
  return index === 0 || item.section !== items[index - 1]?.section;
}
</script>

<style scoped>
/* ─── Drawer ─────────────────────────────────────────────── */
.app-drawer :deep(.v-navigation-drawer__content) {
  display: flex;
  flex-direction: column;
  height: 100%;
  overflow: hidden;
}

.app-drawer__nav {
  flex: 1 1 0;
  overflow-y: auto;
  overflow-x: hidden;
  scrollbar-width: thin;
  scrollbar-color: #cbd5e1 transparent;
}

.app-drawer__nav::-webkit-scrollbar { width: 4px; }
.app-drawer__nav::-webkit-scrollbar-track { background: transparent; }
.app-drawer__nav::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 999px; }
.app-drawer__nav::-webkit-scrollbar-button { display: none; }

.app-drawer__header {
  align-items: center;
  display: flex;
  gap: 8px;
  justify-content: space-between;
  min-height: 64px;
  overflow: hidden;
  padding: 12px 12px 12px 16px;
}

.app-drawer__brand {
  align-items: center;
  display: flex;
  gap: 10px;
  min-width: 0;
}

.app-drawer__brand-icon {
  flex-shrink: 0;
}

.app-drawer__brand-title {
  color: rgb(var(--v-theme-admin-primary));
  font-size: 20px;
  font-weight: 800;
  line-height: 1;
  margin: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.app-drawer__header--rail {
  flex-direction: column;
  gap: 4px;
  justify-content: center;
  padding: 12px 0;
}

.app-drawer__header--rail .app-drawer__brand {
  justify-content: center;
}

.app-drawer__user {
  align-items: center;
  display: flex;
  gap: 10px;
  min-height: 64px;
  overflow: hidden;
  padding: 12px 12px 12px 14px;
}

.app-drawer__user--rail {
  justify-content: center;
  padding: 12px 0;
}

.app-drawer__section {
  color: rgba(var(--v-theme-on-surface), 0.7);
  font-weight: 700;
  min-height: 28px;
  padding-inline-start: 20px !important;
}

/* ─── Main ───────────────────────────────────────────────── */
.app-shell__main {
  background: #f8f7f5;
}

.app-shell__topbar {
  align-items: center;
  background: #fff;
  border-bottom: 1px solid rgba(0, 0, 0, 0.08);
  display: flex;
  gap: 12px;
  justify-content: space-between;
  min-height: 52px;
  padding: 12px 24px;
}

.app-shell__breadcrumbs {
  min-width: 0;
  flex: 1 1 0;
}

.app-shell__breadcrumbs :deep(.v-breadcrumbs) {
  min-width: 0;
}

.app-shell__breadcrumbs :deep(.v-breadcrumbs-item) {
  min-width: 0;
}

.app-shell__breadcrumbs :deep(.v-breadcrumbs-item:last-child) {
  display: inline-block;
  flex: 0 1 auto;
  max-width: 220px;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  vertical-align: bottom;
}

.app-shell__breadcrumb-text {
  display: inline-block;
  max-width: 200px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  vertical-align: bottom;
  cursor: default;
}

.app-shell__topbar-right {
  align-items: center;
  display: flex;
  flex-shrink: 0;
  gap: 4px;
}

.app-shell__page-title {
  align-items: center;
  background: transparent;
  display: flex;
  gap: 16px;
  justify-content: space-between;
  padding: 12px 24px 0;
}

.app-shell__content {
  background: #f8f7f5;
}

.app-shell__main :deep(.v-field) {
  background: #ffffff;
}

.app-shell__main :deep(.v-field--variant-outlined),
.app-shell__main :deep(.v-field--variant-solo),
.app-shell__main :deep(.v-field--variant-filled),
.app-shell__main :deep(.v-field--variant-underlined) {
  background: #ffffff;
}

.app-shell__main :deep(.v-field__overlay) {
  background: #ffffff;
  opacity: 1;
}

.app-shell__main--full-height {
  display: flex;
  flex-direction: column;
  height: 100dvh;
  max-height: 100dvh;
  min-height: 0;
  overflow: hidden;
}

.app-shell__main--full-height .app-shell__topbar,
.app-shell__main--full-height .app-shell__page-title {
  flex-shrink: 0;
}

.app-shell__content--full-height {
  display: flex;
  flex-direction: column;
  flex: 1 1 auto;
  height: auto;
  min-height: 0;
  overflow: hidden;
}

/* ─── Transition ─────────────────────────────────────────── */
.fade-slide-enter-active,
.fade-slide-leave-active {
  transition: opacity 0.15s ease, transform 0.15s ease;
}

.fade-slide-enter-from,
.fade-slide-leave-to {
  opacity: 0;
  transform: translateX(-6px);
}

/* ─── Utilities ──────────────────────────────────────────── */
.min-width-0 { min-width: 0; }
.flex-1 { flex: 1; }
/* Admin presentation is isolated from other AppShell consumers. */
.v-theme--admin .app-drawer { border-right: 1px solid #e2e8f0; }
.v-theme--admin .app-drawer__header { margin: 24px 24px 16px; padding: 16px; min-height: 74px; border: 1px solid #f1f5f9; border-radius: 16px; background: #f8fafc; }
.v-theme--admin .app-drawer__header--rail { margin: 8px 4px; padding: 8px 0; }
.v-theme--admin .app-drawer__brand-title { font-size: 18px; }
.v-theme--admin .app-drawer__brand-caption { color: #94a3b8; font-size: 10px; margin: 6px 0 0; white-space: nowrap; }
.v-theme--admin .app-drawer__nav { padding: 0 16px 16px; }
.v-theme--admin .app-drawer__nav :deep(.v-list-subheader) { color: #94a3b8; font-size: 10px !important; font-weight: 800; letter-spacing: .6px; min-height: 36px; text-transform: uppercase; }
.v-theme--admin .app-drawer__section { padding-inline-start: 16px !important; font-size: 9px !important; }
.v-theme--admin .app-drawer__nav :deep(.v-list-item) { color: #64748b; min-height: 44px; padding: 12px 16px; border-radius: 12px !important; border-right: 4px solid transparent; }
.v-theme--admin .app-drawer__nav :deep(.v-list-item-title) { font-size: 14px; font-weight: 700; }
.v-theme--admin .app-drawer__nav :deep(.v-list-item__prepend > .v-icon) { font-size: 20px; opacity: 1; margin-inline-end: 0; }
.v-theme--admin .app-drawer__nav :deep(.v-list-item--active) { background: #f1f5f9; color: #1e3a8a; border-right-color: #1e3a8a; }
.v-theme--admin .app-drawer__nav :deep(.v-list-item__overlay) { opacity: 0; }
.v-theme--admin .app-drawer__user { margin: 16px; padding: 12px; height: 66px; border: 1px solid #e2e8f0; border-radius: 16px; }
.v-theme--admin .app-drawer__user--rail { margin: 8px 4px; padding: 8px 0; }
.v-theme--admin .app-shell__main,
.v-theme--admin .app-shell__content { background: #f8fafc; }
.v-theme--admin .app-shell__topbar { height: 64px; padding: 0 32px; border-color: #e2e8f0; }
.v-theme--admin .app-shell__breadcrumbs { font-size: 13px; color: #94a3b8; }
.v-theme--admin .app-shell__breadcrumbs :deep(.v-breadcrumbs-item:last-child) { color: #1e293b; font-weight: 700; opacity: 1; }
.v-theme--admin .app-shell__page-title { padding: 24px 24px 0; }
.v-theme--admin .app-shell__page-title h1 { color: #1e3a8a; font-size: 24px !important; font-weight: 800; line-height: 1.5; }
.v-theme--admin .app-shell__page-title p { color: #64748b !important; opacity: 1; margin-top: 4px; font-size: 14px; }
.v-theme--admin .app-shell__page-title :deep(.v-btn) { border-radius: 12px; padding-inline: 24px; box-shadow: 0 4px 6px -1px rgba(30,58,138,.1); }
.v-theme--admin .app-shell__content { padding: 24px !important; }
@media (max-width: 900px) {
  .v-theme--admin .app-shell__page-title { flex-wrap: wrap; }
}
.v-theme--admin .app-drawer__user p { line-height: 20px; margin: 0; }
.v-theme--admin .app-drawer__nav :deep(.v-list-item__prepend .v-list-item__spacer) { width: 12px; }
.v-theme--admin .app-drawer.v-navigation-drawer--rail .app-drawer__nav { padding-inline: 4px; }
.v-theme--admin .app-drawer.v-navigation-drawer--rail .app-drawer__nav :deep(.v-list-item) {
  grid-template-columns: 1fr;
  justify-items: center;
  padding-inline: 0;
  border-right: 0;
  box-shadow: none;
}
.v-theme--admin .app-drawer.v-navigation-drawer--rail .app-drawer__nav :deep(.v-list-item--active) { box-shadow: inset -3px 0 #1e3a8a; }
.v-theme--admin .app-drawer.v-navigation-drawer--rail .app-drawer__nav :deep(.v-list-item__prepend) { justify-content: center; width: 100%; }
.v-theme--admin .app-drawer.v-navigation-drawer--rail .app-drawer__nav :deep(.v-list-item__prepend .v-list-item__spacer) { width: 0; }
.v-theme--admin .app-drawer.v-navigation-drawer--rail .app-drawer__nav :deep(.v-list-item__content) { display: none; }
.v-theme--admin .app-drawer__user [data-testid="shell-user-role"] { font-size: 12px !important; color: #64748b; }
</style>
