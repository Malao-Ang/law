<template>
  <AppShell
    :breadcrumbs="['เมนูหลัก', 'แดชบอร์ดผู้บริหาร']"
    title="แดชบอร์ดผู้บริหาร"
    subtitle="สถิติกำกับดูแลกฎหมาย: เกินกำหนด อัตราปฏิบัติตามกรอบเวลา และงานเดือนถัดไป"
  >
    <template #title-actions>
      <v-btn variant="text" class="text-none" prepend-icon="mdi-refresh" :loading="loading" @click="load">รีเฟรช</v-btn>
    </template>

    <v-alert v-if="errorMessage" type="error" variant="tonal" class="mb-4">{{ errorMessage }}</v-alert>

    <p v-if="data" class="text-body-2 text-medium-emphasis mb-4">ข้อมูล ณ วันที่ {{ data.as_of_label }}</p>

    <v-row v-if="data" class="mb-2">
      <v-col cols="12" sm="6" md="3">
        <v-card border rounded="lg" class="pa-4 h-100">
          <div class="text-body-2 text-medium-emphasis mb-1">เกินกำหนด</div>
          <div class="text-h4 font-weight-bold" :class="data.kpis.overdue > 0 ? 'text-error' : ''">{{ data.kpis.overdue }}</div>
          <div class="text-caption text-medium-emphasis">รายการ</div>
        </v-card>
      </v-col>
      <v-col cols="12" sm="6" md="3">
        <v-card border rounded="lg" class="pa-4 h-100">
          <div class="text-body-2 text-medium-emphasis mb-1">อัตราปฏิบัติตามกรอบเวลา</div>
          <div class="text-h4 font-weight-bold">{{ complianceLabel }}</div>
          <div class="text-caption text-medium-emphasis">
            ทันกำหนด {{ data.kpis.on_time }} / ล่าช้า {{ data.kpis.late }} / ค้างเกินกำหนด {{ data.kpis.overdue }}
          </div>
        </v-card>
      </v-col>
      <v-col cols="12" sm="6" md="3">
        <v-card border rounded="lg" class="pa-4 h-100">
          <div class="text-body-2 text-medium-emphasis mb-1">ต้องดำเนินการเดือน{{ data.next_month_label }}</div>
          <div class="text-h4 font-weight-bold">{{ data.kpis.next_month_count }}</div>
          <div class="text-caption text-medium-emphasis">รายการ</div>
        </v-card>
      </v-col>
      <v-col cols="12" sm="6" md="3">
        <v-card border rounded="lg" class="pa-4 h-100">
          <div class="text-body-2 text-medium-emphasis mb-1">ครบกำหนดใน 30 วัน</div>
          <div class="text-h4 font-weight-bold">{{ data.kpis.due_within_30_days }}</div>
          <div class="text-caption text-medium-emphasis">รายการ</div>
        </v-card>
      </v-col>
    </v-row>

    <v-alert type="info" variant="tonal" density="comfortable" class="mb-4">
      อัตราปฏิบัติตามกรอบเวลาในหน้านี้นับรายการที่ยังค้างเกินกำหนดเป็น "ไม่ทัน" ด้วย
      จึงต่างจากหน้า "ติดตามกำกับดูแล" ที่นับเฉพาะเอกสารที่เผยแพร่แล้ว
    </v-alert>

    <v-row>
      <v-col cols="12" md="6">
        <v-card border rounded="lg" class="pa-4 h-100">
          <div class="d-flex align-center mb-3">
            <span class="text-subtitle-1 font-weight-bold flex-grow-1">เกินกำหนดนานที่สุด</span>
            <v-btn size="small" variant="text" class="text-none" to="/admin/oversight?filter=overdue">ดูทั้งหมด</v-btn>
          </div>
          <v-table density="comfortable" v-if="data && data.overdue_items.length">
            <thead>
              <tr>
                <th>ชื่อกฎหมาย</th>
                <th>หน่วยงาน</th>
                <th class="text-right">เกินกำหนด (วัน)</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in data.overdue_items" :key="item.document_id">
                <td>
                  <router-link :to="`/law/${item.document_id}`" class="text-decoration-none">{{ item.title }}</router-link>
                </td>
                <td>{{ item.unit_name }}</td>
                <td class="text-right text-error font-weight-bold">{{ item.days_overdue }}</td>
              </tr>
            </tbody>
          </v-table>
          <p v-else class="text-medium-emphasis">ไม่มีรายการเกินกำหนด</p>
        </v-card>
      </v-col>
      <v-col cols="12" md="6">
        <v-card border rounded="lg" class="pa-4 h-100">
          <div class="d-flex align-center mb-3">
            <span class="text-subtitle-1 font-weight-bold flex-grow-1">ต้องดำเนินการเดือน{{ data?.next_month_label }}</span>
            <v-btn size="small" variant="text" class="text-none" to="/admin/oversight?filter=next">ดูทั้งหมด</v-btn>
          </div>
          <v-table density="comfortable" v-if="data && data.next_month.length">
            <thead>
              <tr>
                <th>ชื่อกฎหมาย</th>
                <th>หน่วยงาน</th>
                <th>วันที่ต้องทำ</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in data.next_month" :key="item.document_id">
                <td>
                  <router-link :to="`/law/${item.document_id}`" class="text-decoration-none">{{ item.title }}</router-link>
                </td>
                <td>{{ item.unit_name }}</td>
                <td>{{ formatThaiDate(item.next_action_date) }}</td>
              </tr>
            </tbody>
          </v-table>
          <p v-else class="text-medium-emphasis">ไม่มีรายการในเดือนถัดไป</p>
        </v-card>
      </v-col>
    </v-row>
  </AppShell>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import AppShell from '../../components/shared/AppShell.vue';
import { jsonRequest } from '../../api/client';
import { formatThaiDate } from '../../utils/thaiDate';

interface DrillItem {
  document_id: string;
  title: string;
  law_type: string;
  unit_name: string;
  status: string | null;
  responsible_name: string;
}
interface OverdueItem extends DrillItem { due_date: string | null; due_label: string | null; days_overdue: number }
interface NextMonthItem extends DrillItem { next_action_date: string | null; next_action_label: string | null }
interface ExecutiveDashboard {
  as_of: string;
  as_of_label: string;
  next_month_label: string;
  kpis: {
    tracked: number; overdue: number; on_time: number; late: number;
    compliance_rate: number | null; next_month_count: number; due_within_30_days: number;
  };
  compliance_trend: { month: string; label: string; on_time: number; late: number; overdue: number; rate: number | null }[];
  overdue_by_age: { key: string; label: string; count: number }[];
  by_status: { key: string; label: string; count: number }[];
  by_unit?: { unit_code: string | null; unit_name: string; overdue: number; on_time: number; late: number }[];
  overdue_items: OverdueItem[];
  next_month: NextMonthItem[];
}

const data = ref<ExecutiveDashboard | null>(null);
const loading = ref(false);
const errorMessage = ref('');

const complianceLabel = computed(() => {
  const rate = data.value?.kpis.compliance_rate;
  return rate === null || rate === undefined ? 'ยังไม่มีข้อมูล' : `${rate}%`;
});

async function load(): Promise<void> {
  loading.value = true;
  errorMessage.value = '';
  try {
    data.value = await jsonRequest<ExecutiveDashboard>('/api/dashboard/executive');
  } catch (error) {
    errorMessage.value = error instanceof Error && /[ก-๙]/.test(error.message) ? error.message : 'โหลดข้อมูลไม่สำเร็จ กรุณาลองใหม่';
  } finally {
    loading.value = false;
  }
}

onMounted(load);
</script>
