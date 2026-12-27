<!-- apps/app-laravel/resources/js/components/admin/DocumentPipelineTable.vue -->
<template>
  <v-card border rounded="lg">
    <div class="d-flex align-center pa-5 pb-3">
      <v-icon icon="mdi-file-document-multiple-outline" class="me-2" />
      <span class="text-subtitle-1 font-weight-bold flex-grow-1">รายการเอกสารที่นำเข้า</span>
      <v-chip color="admin-primary" variant="tonal" rounded="pill" size="small">{{ rows.length }} รายการ</v-chip>
    </div>
    <v-divider />

    <div class="pipeline-filter-bar d-flex flex-wrap pa-4 pb-0">
      <v-text-field
        v-model="filterText"
        class="pipeline-filter-search"
        prepend-inner-icon="mdi-magnify"
        placeholder="ค้นหาเอกสาร..."
        clearable
        density="compact"
        variant="outlined"
        hide-details
      />
      <div class="pipeline-filter-selects">
        <v-select
          v-model="filterType"
          class="pipeline-filter-select"
          :items="lawTypeOptions"
          clearable
          density="compact"
          variant="outlined"
          hide-details
          label="ประเภท: ทั้งหมด"
        />
        <v-select
          v-model="filterLifecycle"
          class="pipeline-filter-select"
          :items="lifecycleOptions"
          item-title="title"
          item-value="value"
          clearable
          density="compact"
          variant="outlined"
          hide-details
          label="ความคืบหน้า: ทั้งหมด"
        />
      </div>
    </div>

    <v-data-table
      :headers="headers"
      :items="rows"
      :items-per-page="10"
      :loading="loading"
      item-value="documentId"
      density="comfortable"
      class="pipeline-table"
    >
      <template #item.no="{ item }">
        <span class="text-caption text-medium-emphasis">{{ item.no }}</span>
      </template>

      <template #item.title="{ item }">
        <v-tooltip :text="item.title" location="top">
          <template #activator="{ props: tooltipProps }">
            <span v-bind="tooltipProps" class="pipeline-title text-body-2 font-weight-medium">{{ tableValue(item.title) }}</span>
          </template>
        </v-tooltip>
      </template>

      <template #item.ownership="{ item }">
        <span class="text-body-2">{{ tableValue(item.uploadedBy) }}</span>
      </template>
      <template #item.lawType="{ item }">
        <v-chip v-if="item.lawType" size="small" color="admin-primary" variant="tonal">
          {{ typeLabel(item.lawType) }}
        </v-chip>
        <span v-else>-</span>
      </template>

      <template #item.lawStatus="{ item }">
        <v-chip
          v-if="item.lawStatus"
          size="small"
          :color="statusColor(item.lawStatus) || 'warning'"
          variant="tonal"
        >
          {{ statusLabel(item.lawStatus) }}
        </v-chip>
        <span v-else>-</span>
      </template>

      <template #item.lifecycle="{ item }">
        <v-chip
          size="small"
          :color="item.lifecycle.color"
          :prepend-icon="item.lifecycle.icon"
          variant="tonal"
          rounded="pill"
        >
          {{ item.lifecycle.label }}
        </v-chip>
      </template>

      <template #item.access="{ item }">
        <v-chip
          size="small"
          :color="item.accessScope === 'public' ? 'success' : 'grey'"
          variant="tonal"
        >
          {{ item.accessScope === 'public' ? 'Public' : 'Private' }}
        </v-chip>
      </template>

      <template #item.updatedAt="{ item }">
        <span class="text-caption">{{ tableValue(item.updatedAt) }}</span>
      </template>

      <template #item.actions="{ item }">
        <div class="d-flex align-center ga-1 justify-center">
          <v-progress-circular
            v-if="stageDef(item.stage).action.type === 'none' && item.stage !== 'failed' && item.stage !== 'public'"
            indeterminate
            size="18"
            width="2"
            color="admin-primary"
          />
          <v-btn
            v-else-if="stageDef(item.stage).action.type !== 'none'"
            size="small"
            variant="tonal"
            color="admin-primary"
            :title="rowActionLabel(item) || 'ดูเอกสาร'"
            :aria-label="rowActionLabel(item) || 'ดูเอกสาร'"
            :disabled="!canRunAction(item)"
            @click="runAction(item)"
          >{{ rowActionLabel(item) || 'ดูเอกสาร' }}</v-btn>

          <v-btn
            v-if="item.stage === 'failed'"
            prepend-icon="mdi-delete-outline"
            size="small"
            variant="tonal"
            color="error"
            title="ลบประวัติอัปโหลด"
            :loading="deletingId === item.documentId"
            :disabled="!item.can?.delete || (deletingId !== null && deletingId !== item.documentId)"
            @click="confirmDelete(item)"
          >ลบ</v-btn>

          <v-btn
            v-else
            icon="mdi-delete-outline"
            size="small"
            variant="text"
            color="error"
            title="ลบประวัติอัปโหลด"
            :loading="deletingId === item.documentId"
            :disabled="!item.can?.delete || (deletingId !== null && deletingId !== item.documentId)"
            @click="confirmDelete(item)"
          />

        </div>
      </template>

      <template #no-data>
        <div class="pa-6 text-center text-medium-emphasis">ยังไม่มีเอกสารในระบบ</div>
      </template>
    </v-data-table>
  </v-card>
</template>

<script setup lang="ts">
import { tableValue, isEmptyTableValue } from '../../utils/tableValue';
import { computed, onMounted, onBeforeUnmount, ref } from 'vue';
import { useRouter } from 'vue-router';
import Swal from 'sweetalert2';
import { deleteDocument, listDocuments } from '../../api/client';
import { warnActiveChildrenBeforeDelete } from '../../utils/activeChildWarning';
import type { DocumentListItem } from '../../types/document';
import { useSnackbarStore } from '../../stores/snackbarStore';
import { formatThaiDateNumeric } from '../../utils/thaiDate';
import { lifecycleStatus, type LifecycleStatus } from '../../utils/lifecycleStatus';
import { useLawStatus } from '../../composables/useLawStatus';
import {
  deleteStage, deriveStage, deriveStageForDocument, deriveStageFromWorkflow, laterStage, nextStage, readStages, writeStage,
  STAGE_MAP, type StageKey,
} from '../../data/documentPipeline';
import { useLawType } from '../../composables/useLawType';

const { typeLabel } = useLawType();

interface Row {
  no: number;
  documentId: string;
  can?: import('../../types/document').DocumentCapabilities;
  uploadedBy: string;
  responsible: string;
  ownerUnitCode: string;
  title: string;
  updatedAt: string;
  stage: StageKey;            // still drives the action button column
  lawType: string;
  lawStatus: string;
  documentType: 'new' | 'old';
  lifecycle: LifecycleStatus;
  accessScope: 'public' | 'private';
}

const router = useRouter();
const snackbar = useSnackbarStore();
const { draftCode, statusColor, statusLabel } = useLawStatus();
const docs = ref<DocumentListItem[]>([]);
const localStages = ref<Record<string, StageKey>>(readStages());
const loading = ref(false);
const deletingId = ref<string | null>(null);
let pollTimer: ReturnType<typeof setTimeout> | null = null;

const filterText = ref<string | null>('');
const filterType = ref<string | null>(null);
const filterLifecycle = ref<string | null>(null);

const lifecycleOptions = [
  { title: 'ร่าง (กำลังดำเนินการ)', value: 'draft' },
  { title: 'รอลงนาม', value: 'waiting' },
  { title: 'ลงนามสำเร็จ', value: 'signed' },
  { title: 'เผยแพร่แล้ว', value: 'published' },
  { title: 'ถูกปฏิเสธ / ยกเลิก', value: 'rejected_cancelled' },
  { title: 'ล้มเหลว', value: 'failed' },
];

const filteredDocs = computed(() => {
  const needle = (filterText.value ?? '').trim().toLowerCase();

  return docs.value.filter((d) => {
    const searchableTitle = (d.title || d.document_id || d.source_file || '').toLowerCase();
    return (!needle || searchableTitle.includes(needle)) &&
    (!filterType.value || d.law_type === filterType.value) &&
    (!filterLifecycle.value || lifecycleStatus(d, effectiveStage(d)).bucket === filterLifecycle.value);
  });
});

// Unique law_type values from loaded docs for the type filter
const lawTypeOptions = computed(() =>
  [...new Set(docs.value.map((d) => d.law_type).filter(Boolean))] as string[]
);

const headers = [
  { title: 'ลำดับ', key: 'no', sortable: false, width: 56, align: 'center' as const, headerProps: { align: 'center' as const } },
  { title: 'เอกสาร', key: 'title', sortable: false, width: 260, align: 'center' as const, headerProps: { align: 'center' as const }, cellProps: ({ item }: { item: Row }) => ({ align: isEmptyTableValue(item.title) ? 'center' as const : 'start' as const }) },
  { title: 'ประเภท', key: 'lawType', sortable: false, width: 100, align: 'center' as const, headerProps: { align: 'center' as const } },
  { title: 'ความคืบหน้า', key: 'lifecycle', sortable: false, width: 200, align: 'center' as const, headerProps: { align: 'center' as const } },
  { title: 'สถานะบังคับใช้', key: 'lawStatus', sortable: false, width: 120, align: 'center' as const, headerProps: { align: 'center' as const } },
  { title: 'การเข้าถึง', key: 'access', sortable: false, width: 100, align: 'center' as const, headerProps: { align: 'center' as const } },
  { title: 'อัปเดตล่าสุด', key: 'updatedAt', sortable: false, width: 130, align: 'center' as const, headerProps: { align: 'center' as const } },
  { title: 'ผู้อัปโหลด', key: 'ownership', sortable: false, width: 180, align: 'center' as const, headerProps: { align: 'center' as const }, cellProps: ({ item }: { item: Row }) => ({ align: isEmptyTableValue(item.uploadedBy) ? 'center' as const : 'start' as const }) },
  { title: 'การดำเนินการ', key: 'actions', sortable: false, width: 170, align: 'center' as const, headerProps: { align: 'center' as const } },
];

function effectiveStage(doc: DocumentListItem): StageKey {
  // Old docs follow a fixed path   no localStorage overrides needed
  if (doc.document_type === 'old') {
    return deriveStageForDocument({
      status: doc.status,
      document_type: doc.document_type,
      workflow_completed_step: doc.workflow_completed_step,
    });
  }
  // New docs: derive backend+workflow stage, then apply localStorage admin override on top
  const base = deriveStageForDocument({
    status: doc.status,
    document_type: doc.document_type,
    workflow_completed_step: doc.workflow_completed_step,
  });
  if (base === 'failed') return 'failed';
  const stored = localStages.value[doc.document_id];
  return stored ? laterStage(base, stored) : base;
}

const rows = computed<Row[]>(() =>
  filteredDocs.value.map((doc, index) => {
    const stage = effectiveStage(doc);
    return {
      no: index + 1,
      documentId: doc.document_id,
      can: doc.can,
      uploadedBy: doc.uploaded_by?.name || doc.uploaded_by?.username || 'ไม่ระบุ',
      responsible: doc.responsible?.name || doc.responsible?.username || 'ดูแลโดย Super Admin',
      ownerUnitCode: doc.owner_unit_code || 'ไม่ระบุ',
      title: doc.title || doc.document_id,
      updatedAt: formatDate(doc.updated_at),
      stage,
      lawType: doc.law_type ?? '',
      lawStatus: doc.law_status || (!doc.published_date ? draftCode.value : ''),
      documentType: doc.document_type ?? 'new',
      lifecycle: lifecycleStatus(doc, stage),
      accessScope: doc.access_scope === 'public' ? 'public' : 'private',
    };
  }),
);

function stageDef(stage: StageKey) {
  return STAGE_MAP[stage];
}

function actionLabel(stage: StageKey): string {
  const a = STAGE_MAP[stage].action;
  return a.type === 'none' ? '' : a.label;
}

function setStage(documentId: string, stage: StageKey): void {
  localStages.value = { ...localStages.value, [documentId]: stage };
  writeStage(documentId, stage);
}

function canRunAction(row: Row): boolean {
  if (isOldInfoStage(row)) return Boolean(row.can?.edit);
  const action = STAGE_MAP[row.stage].action;
  if (action.type === 'route') {
    const path = action.to(row.documentId);
    if (path.includes('/esign')) return Boolean(row.can?.esign || row.can?.cancel_esign || row.can?.publish);
    if (path.includes('/permissions')) return Boolean(row.can?.publish);
    if (path.startsWith('/law/') || path.endsWith('/edit') || path.endsWith('/preview')) return true;
  }
  return Boolean(row.can?.edit);
}

function runAction(row: Row): void {
  if (isOldInfoStage(row)) {
    router.push(`/documents/${row.documentId}/law-info`);
    return;
  }
  const action = STAGE_MAP[row.stage].action;
  if (action.type === 'route') {
    router.push(action.to(row.documentId));
  } else if (action.type === 'advance') {
    setStage(row.documentId, nextStage(row.stage));
  }
}

function isOldInfoStage(row: Row): boolean {
  return row.documentType === 'old' && row.stage === 'info';
}

function rowActionLabel(row: Row): string {
  if (isOldInfoStage(row)) return 'แก้ไข';
  return actionLabel(row.stage);
}

async function confirmDelete(row: Row): Promise<void> {
  deletingId.value = row.documentId;
  try {
    if (!await warnActiveChildrenBeforeDelete(row.documentId, typeLabel, () => {
      deletingId.value = null;
    })) {
      return;
    }
  } finally {
    deletingId.value = null;
  }

  const confirmed = await Swal.fire({
    icon: 'warning',
    title: 'ลบประวัติอัปโหลด?',
    text: row.title,
    showCancelButton: true,
    confirmButtonText: 'ลบ',
    cancelButtonText: 'ยกเลิก',
    confirmButtonColor: '#b42318',
    cancelButtonColor: '#64748b',
  });
  if (!confirmed.isConfirmed) return;

  deletingId.value = row.documentId;
  try {
    await deleteDocument(row.documentId);
    delete localStages.value[row.documentId];
    localStages.value = { ...localStages.value };
    deleteStage(row.documentId);
    await load();
    snackbar.success('ลบประวัติอัปโหลดแล้ว');
  } catch (err) {
    snackbar.error(err instanceof Error ? err.message : 'ลบประวัติอัปโหลดไม่สำเร็จ');
  } finally {
    deletingId.value = null;
  }
}

function formatDate(iso?: string | null): string {
  if (!iso) return ' ';
  return formatThaiDateNumeric(iso) || ' ';
}

function hasActive(): boolean {
  return docs.value.some((d) => ['queued', 'processing', 'ingesting'].includes(d.status));
}

async function load(): Promise<void> {
  try {
    const res = await listDocuments();
    docs.value = res.documents ?? [];
  } finally {
    schedulePoll();
  }
}

function schedulePoll(): void {
  if (pollTimer) clearTimeout(pollTimer);
  if (hasActive()) {
    pollTimer = setTimeout(() => void load(), 2000);
  }
}

onMounted(async () => {
  loading.value = true;
  await load();
  loading.value = false;
});

onBeforeUnmount(() => {
  if (pollTimer) clearTimeout(pollTimer);
});

defineExpose({ load });
</script>

<style scoped>
.pipeline-table :deep(thead th) {
  color: rgba(var(--v-theme-secondary), 0.6) !important;
  font-size: 0.75rem !important;
  font-weight: 600 !important;
}

.pipeline-table :deep(tbody td) {
  padding-block: 10px;
}

.pipeline-table :deep(tbody tr) {
  height: 60px;
}

.pipeline-table :deep(td .v-btn--size-small) {
  font-size: 0.75rem;
  height: 30px;
  padding-inline: 10px;
}

.pipeline-title {
  display: inline-block;
  max-width: 240px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  vertical-align: bottom;
}

.pipeline-filter-bar {
  align-items: flex-start;
  column-gap: 24px;
  justify-content: space-between;
  row-gap: 14px;
}

.pipeline-filter-search {
  flex: 1 1 360px;
  min-width: 320px;
}

.pipeline-filter-selects {
  align-items: flex-start;
  column-gap: 14px;
  display: flex;
  flex: 0 0 auto;
  flex-wrap: nowrap;
  justify-content: flex-end;
  row-gap: 12px;
}

.pipeline-filter-select {
  flex: 0 0 190px;
  width: 190px;
}

.pipeline-filter-select:last-child {
  flex-basis: 210px;
  width: 210px;
}

.pipeline-sel-bar {
  background: rgba(var(--v-theme-admin-primary), 0.05);
  border-bottom: 1px solid rgba(var(--v-theme-admin-primary), 0.12);
}

@media (max-width: 1100px) {
  .pipeline-filter-selects {
    flex-basis: 100%;
    flex-wrap: wrap;
    justify-content: flex-end;
  }
}

@media (max-width: 720px) {
  .pipeline-filter-search,
  .pipeline-filter-select {
    flex-basis: 100%;
    min-width: 0;
    width: 100%;
  }

  .pipeline-filter-selects {
    flex-basis: 100%;
    justify-content: stretch;
  }
}
</style>
