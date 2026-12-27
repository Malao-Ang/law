<template>
  <div class="rel-tree">
    <div class="rel-tree__same-row">
      <div class="rel-tree__branch">
        <div v-if="node.level > 0" class="rel-tree__edge">{{ relationTypeLabel(node.edgeType) }}</div>

        <div class="rel-tree__node" :class="{ 'is-root': node.level === 0 }">
          <div class="rel-tree__card" :class="{ 'is-current': isCurrent }" @click="$emit('open', node.row.id)">
            <div class="d-flex align-center ga-2 mb-2">
              <DocBadge v-if="typeBadge" :type="typeBadge" />
              <v-chip
                v-if="versionLabel"
                size="x-small"
                :color="themeColor"
                variant="tonal"
              >{{ versionLabel }}</v-chip>
              <v-spacer />
              <v-chip v-if="node.level === 0" size="x-small" :color="themeColor" variant="flat">
                เอกสารปัจจุบัน
              </v-chip>
            </div>
            <div class="rel-tree__title">{{ node.row.title }}</div>
            <div class="rel-tree__meta">
              <span v-if="node.row.rawDate"><v-icon icon="mdi-calendar-outline" size="12" /> {{ node.row.editedAt }}</span>
              <span v-if="node.row.org"><v-icon icon="mdi-office-building-outline" size="12" /> {{ node.row.org }}</span>
            </div>
            <div class="text-caption mt-2" :class="statusClass(node.row.metaStatus || node.row.workflowStage)">
              สถานะ: {{ displayStatus(node.row.metaStatus, node.row.workflowStage) }}
            </div>
          </div>
        </div>

        <div v-if="node.children.length" class="rel-tree__children">
          <div class="rel-tree__level-label">
            {{ node.level === 0 ? 'ระดับลำดับรองที่ 1' : `ระดับที่ ${node.level + 1}` }}
          </div>
          <div class="rel-tree__row">
            <RelationTreeView
              v-for="child in visibleChildren"
              :key="child.row.id"
              :node="child"
              :current-id="currentId"
              :theme-color="themeColor"
              @select="$emit('select', $event)"
              @open="$emit('open', $event)"
            />
            <button
              v-if="hasHiddenChildren"
              type="button"
              class="rel-tree__more"
              aria-label="แสดงกฎหมายที่เหลือในระดับเดียวกัน"
              @click="showAllChildren = true"
            >…</button>
          </div>
        </div>
      </div>

      <div v-if="canTogglePeers" class="rel-tree__peers" :class="{ 'has-edge': node.level > 0 }">
        <button
          type="button"
          class="rel-tree__toggle"
          :aria-expanded="expanded"
          @click.stop="expanded = !expanded"
        >
          <v-icon :icon="expanded ? 'mdi-chevron-left' : 'mdi-chevron-right'" size="18" />
          <span>{{ expanded ? 'ย่อ' : 'แก้ไขการปรับปรุง' }}</span>
        </button>

        <SameLevelInlineChain
          v-if="expanded"
          :versions="peers"
          :chain="node.sameLevelVersions"
          :current-id="currentId ?? node.row.id"
          :theme-color="themeColor"
          @select="$emit('select', $event)"
        />
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { relationTypeLabel } from '../../types/lawRelation';
import { previewSameLevelItems, sameLevelVersionLabel, type RelTreeNode } from '../../composables/useShowRelations';
import { useLawStatus } from '../../composables/useLawStatus';
import DocBadge from './DocBadge.vue';
import { lawTypeToBadge } from './lawBadge';
import SameLevelInlineChain from './SameLevelInlineChain.vue';

defineOptions({ name: 'RelationTreeView' });
const props = defineProps<{
  node: RelTreeNode;
  currentId?: string;
  themeColor?: string;
}>();
defineEmits<{ select: [id: string]; open: [id: string] }>();

const expanded = ref(true);
const showAllChildren = ref(false);
const themeColor = computed(() => props.themeColor ?? 'admin-primary');
const childSetKey = computed(() =>
  `${props.node.row.id}|${props.node.children.map((child) => child.row.id).sort().join('\0')}`,
);
watch(childSetKey, () => { showAllChildren.value = false; });
const visibleChildren = computed(() => previewSameLevelItems(props.node.children, showAllChildren.value));
const hasHiddenChildren = computed(() => visibleChildren.value.length < props.node.children.length);

const isCurrent = computed(() =>
  props.node.level === 0 || props.node.row.id === props.currentId,
);

const versionChain = computed(() => props.node.sameLevelVersions ?? []);

const peers = computed(() =>
  versionChain.value.filter((row) => row.id !== props.node.row.id),
);

const versionLabel = computed(() =>
  sameLevelVersionLabel(versionChain.value, props.node.row.id),
);
const typeBadge = computed(() => lawTypeToBadge(props.node.row.lawType));
const { statusLabel, isRepealed, isInForce } = useLawStatus();

const canTogglePeers = computed(() => peers.value.length > 0);

function displayStatus(metaStatus: string, workflowStage: string): string {
  if (metaStatus) return statusLabel(metaStatus) || metaStatus;
  return workflowStage || ' ';
}

function statusClass(status: string): string {
  if (isRepealed(status) || status.includes('ยกเลิก')) return 'text-error';
  if (isInForce(status) || status.includes('มีผล') || status === 'เผยแพร่' || status === 'ใช้บังคับ' || status === 'บังคับใช้') {
    return 'text-success';
  }
  return 'text-medium-emphasis';
}
</script>

<style scoped>
.rel-tree {
  display: flex;
  flex-direction: column;
  align-items: center;
  min-width: 240px;
}

.rel-tree__same-row {
  display: flex;
  flex-direction: row;
  align-items: flex-start;
  justify-content: center;
  gap: 12px;
  width: max-content;
  max-width: 100%;
}

.rel-tree__branch {
  display: flex;
  flex-direction: column;
  align-items: center;
  min-width: 280px;
}

.rel-tree__peers {
  display: flex;
  flex-direction: row;
  align-items: center;
  gap: 12px;
  padding-top: 8px;
}

.rel-tree__peers.has-edge {
  padding-top: 42px;
}

.rel-tree__node {
  display: flex;
  flex-direction: column;
  align-items: center;
  width: 280px;
  flex-shrink: 0;
}

.rel-tree__edge {
  color: #64748b;
  font-size: 12px;
  font-weight: 600;
  margin-bottom: 8px;
  position: relative;
  padding-top: 18px;
}

.rel-tree__edge::before {
  content: '';
  position: absolute;
  top: 0;
  left: 50%;
  height: 14px;
  border-left: 2px solid #cbd5e1;
}

.rel-tree__card {
  width: 100%;
  padding: 14px 16px;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
  cursor: pointer;
  transition: border-color 0.15s, box-shadow 0.15s;
}

.rel-tree__card:hover {
  border-color: #1e3a8a;
  box-shadow: 0 2px 8px rgba(30, 58, 138, 0.12);
}

.rel-tree__card.is-current {
  border-color: #1e3a8a;
  box-shadow: 0 0 0 3px rgba(30, 58, 138, 0.08);
}

.rel-tree__title {
  font-size: 14px;
  font-weight: 700;
  line-height: 1.45;
  color: #1e293b;
}

.rel-tree__meta {
  color: #64748b;
  display: flex;
  flex-wrap: wrap;
  font-size: 12px;
  gap: 8px;
  margin-top: 8px;
}

.rel-tree__meta span {
  align-items: center;
  display: inline-flex;
  gap: 3px;
  min-width: 0;
}

.rel-tree__toggle {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  flex-shrink: 0;
  padding: 6px 8px;
  border: 1px solid #cbd5e1;
  border-radius: 999px;
  background: #f8fafc;
  color: #475569;
  font-size: 11px;
  font-weight: 700;
  cursor: pointer;
}

.rel-tree__children {
  display: flex;
  flex-direction: column;
  align-items: center;
  width: 100%;
  margin-top: 8px;
  position: relative;
}

.rel-tree__children::before {
  content: '';
  position: absolute;
  top: 0;
  left: 50%;
  height: 18px;
  border-left: 2px solid #cbd5e1;
}

.rel-tree__level-label {
  margin: 18px 0 12px;
  padding: 2px 10px;
  border-radius: 999px;
  background: #f1f5f9;
  color: #475569;
  font-size: 12px;
  font-weight: 700;
  z-index: 1;
}

.rel-tree__row {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  align-items: flex-start;
  gap: 20px 24px;
  width: 100%;
}

.rel-tree__more {
  align-self: flex-start;
  margin-top: 42px;
  width: 72px;
  min-height: 88px;
  border: 1px dashed #94a3b8;
  border-radius: 12px;
  background: #fff;
  color: #334155;
  font-size: 22px;
  font-weight: 700;
  letter-spacing: 2px;
  cursor: pointer;
}

.rel-tree__more:hover,
.rel-tree__more:focus-visible {
  border-color: #1e3a8a;
  color: #1e3a8a;
  background: #f8fafc;
  outline: none;
}
</style>
