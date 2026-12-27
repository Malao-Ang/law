<template>
  <AppShell
    :breadcrumbs="['เมนูหลัก', 'แดชบอร์ด']"
    title="แดชบอร์ด"
    subtitle="ดูว่ากฎหมายฉบับไหนเลยกำหนด ทำทันกี่เปอร์เซ็นต์ และเดือนหน้าต้องทำอะไร"
  >
    <template #title-actions>
      <v-btn variant="tonal" class="text-none" prepend-icon="mdi-tune-variant" @click="customizeOpen = true">ปรับแต่งแดชบอร์ด</v-btn>
      <v-btn variant="text" class="text-none ml-3" prepend-icon="mdi-refresh" :loading="loading" @click="load">รีเฟรช</v-btn>
    </template>

    <v-alert v-if="errorMessage" type="error" variant="tonal" class="mb-4">{{ errorMessage }}</v-alert>

    <v-card border rounded="lg" class="pa-3 mb-4">
      <div class="dash-filters">
        <v-select v-model="period" :items="periodOptions" label="ช่วงเวลา" density="compact" variant="outlined" hide-details class="dash-filters__period" />
        <template v-if="period === 'custom'">
          <v-text-field v-model="customFrom" type="month" label="ตั้งแต่เดือน" density="compact" variant="outlined" hide-details :max="customTo || asOfMonth" />
          <v-text-field v-model="customTo" type="month" label="ถึงเดือน" density="compact" variant="outlined" hide-details :min="customFrom" :max="asOfMonth" />
        </template>
        <v-select v-if="unitOptions.length > 1" v-model="filterUnit" :items="unitOptions" label="หน่วยงาน" density="compact" variant="outlined" hide-details clearable />
        <v-select v-model="filterType" :items="typeOptions" label="ประเภทกฎหมาย" density="compact" variant="outlined" hide-details clearable />
        <v-select v-model="filterGroup" :items="groupOptions" label="หมวดกฎหมาย" density="compact" variant="outlined" hide-details clearable />
        <v-btn variant="text" class="text-none dash-filters__reset" @click="resetFilters">ล้างตัวกรอง</v-btn>
      </div>
    </v-card>

    <template v-if="data">
      <template v-for="key in visibleSections" :key="key">
        <!-- สรุปวันนี้ -->
        <v-card v-if="key === 'brief'" border rounded="lg" class="pa-4 mb-4">
          <div class="d-flex align-baseline ga-2 mb-3">
            <span class="text-subtitle-1 font-weight-bold">สรุปวันนี้</span>
            <span class="text-caption text-medium-emphasis">ข้อมูล ณ {{ data.as_of_label }}</span>
          </div>
          <div class="dash-brief">
            <component
              :is="entry.tab ? 'button' : 'div'"
              v-for="entry in briefItems"
              :key="entry.label"
              type="button"
              class="dash-brief__item"
              :class="entry.count ? `dash-brief__item--${entry.tone}` : 'dash-brief__item--none'"
              @click="entry.tab && jumpToQueue(entry.tab)"
            >
              <span class="dash-brief__dot" />
              <span class="dash-brief__num">{{ entry.count }}</span>
              <span class="dash-brief__text">{{ entry.label }}<small>{{ entry.sub }}</small></span>
            </component>
          </div>
        </v-card>

        <!-- ตัวเลขหลัก -->
        <v-row v-else-if="key === 'kpis'" class="mb-1">
          <v-col cols="12" md="4">
            <v-card border rounded="lg" class="pa-4 h-100 d-flex flex-column">
              <div class="text-subtitle-1 font-weight-bold">กฎหมายที่เกินกำหนดเวลา</div>
              <div class="dash-kpi__value" :class="stats.overdue.length ? 'text-error' : 'text-success'">
                {{ stats.overdue.length }}<small>ฉบับ</small>
              </div>
              <div class="text-body-2 text-medium-emphasis">เลยวันที่ต้องดำเนินการแล้ว แต่ยังไม่ประกาศหรือปิดงาน</div>
              <v-spacer />
              <v-btn variant="text" color="admin-primary" class="text-none px-0 mt-2 align-self-start" append-icon="mdi-arrow-right" @click="jumpToQueue('overdue')">ดูรายการและแจ้งเตือน</v-btn>
            </v-card>
          </v-col>
          <v-col cols="12" md="4">
            <v-card border rounded="lg" class="pa-4 h-100 d-flex flex-column">
              <div class="text-subtitle-1 font-weight-bold">อัตราการปฏิบัติตามกรอบเวลา</div>
              <div class="dash-kpi__value" :class="`text-${rateTone(stats.rate)}`">
                <template v-if="stats.rate === null"><span class="text-h6">ยังคำนวณไม่ได้</span></template>
                <template v-else>{{ stats.rate }}<small>%</small></template>
              </div>
              <v-progress-linear v-if="stats.rate !== null" :model-value="stats.rate" :color="rateTone(stats.rate)" height="8" rounded class="mb-2" />
              <div class="text-body-2 text-medium-emphasis">
                <template v-if="stats.base">
                  ทำเสร็จทันกำหนด <b>{{ stats.onTime }}</b> จาก <b>{{ stats.base }}</b> ฉบับที่ถึงกำหนดแล้วใน{{ periodLabel }}
                  (ล่าช้า {{ stats.late }}, ยังค้าง {{ stats.overdueInRange }}) · เป้าหมาย {{ prefs.target }}%
                </template>
                <template v-else>ยังไม่มีฉบับที่ถึงกำหนดใน{{ periodLabel }}</template>
              </div>
            </v-card>
          </v-col>
          <v-col cols="12" md="4">
            <v-card border rounded="lg" class="pa-4 h-100 d-flex flex-column">
              <div class="text-subtitle-1 font-weight-bold">ต้องดำเนินการเดือนหน้า ({{ data.next_month_label }})</div>
              <div class="dash-kpi__value" :class="stats.next.length ? 'text-warning' : ''">
                {{ stats.next.length }}<small>ฉบับ</small>
              </div>
              <div class="text-body-2 text-medium-emphasis">
                <template v-if="stats.soon.length">และยังมี <b>{{ stats.soon.length }} ฉบับ</b>ที่ต้องเสร็จก่อนภายใน {{ prefs.soon }} วันนี้</template>
                <template v-else>ไม่มีงานใกล้ครบกำหนดภายใน {{ prefs.soon }} วัน</template>
              </div>
              <v-spacer />
              <v-btn variant="text" color="admin-primary" class="text-none px-0 mt-2 align-self-start" append-icon="mdi-arrow-right" @click="jumpToQueue('next')">ดูงานเดือนหน้า</v-btn>
            </v-card>
          </v-col>
        </v-row>

        <!-- ยังไม่มีผู้รับผิดชอบ -->
        <v-alert v-else-if="key === 'owners' && stats.noOwner.length" type="warning" variant="tonal" density="comfortable" class="dash-owner-alert mt-3 mb-4">
          <div class="d-flex align-center flex-wrap ga-3">
            <span class="flex-grow-1">
              <b>{{ stats.noOwner.length }} ฉบับ</b>ที่เกินหรือใกล้ครบกำหนดยังไม่ได้กำหนดอีเมลผู้รับผิดชอบ
              ระบบจึงส่งอีเมลแจ้งเตือนล่วงหน้าไม่ได้
            </span>
            <v-btn variant="tonal" color="warning" class="text-none" @click="jumpToQueue('noOwner')">ดูรายการ</v-btn>
          </div>
        </v-alert>

        <!-- รายการที่ต้องเร่งแก้ไข -->
        <v-card v-else-if="key === 'queue'" id="dash-queue" border rounded="lg" class="pa-4 mb-4">
          <div class="d-flex flex-wrap align-start ga-3 mb-3">
            <div class="flex-grow-1">
              <div class="text-subtitle-1 font-weight-bold">รายการที่ต้องเร่งแก้ไข</div>
              <div class="text-body-2 text-medium-emphasis">เรียงจากเร่งด่วนที่สุด กดชื่อเพื่อเปิดกฎหมาย หรือส่งอีเมลเตือนผู้รับผิดชอบจากแถวได้เลย</div>
            </div>
            <v-chip-group v-model="queueTab" mandatory selected-class="dash-tab--active" class="dash-tabs">
              <v-chip v-for="tab in queueTabs" :key="tab.value" :value="tab.value" variant="outlined" class="dash-tab">
                {{ tab.label }}<span class="dash-tab__count">{{ queueLists[tab.value].length }}</span>
              </v-chip>
            </v-chip-group>
          </div>
          <v-table density="comfortable" class="dash-table">
            <thead>
              <tr>
                <th>ความเร่งด่วน</th>
                <th>กฎหมาย</th>
                <th>หน่วยงาน</th>
                <th>ขั้นตอนตอนนี้</th>
                <th>ผู้รับผิดชอบ</th>
                <th>ทำต่อ</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in queueRows" :key="item.document_id">
                <td class="text-center"><v-chip size="small" variant="tonal" :color="urgency(item).color">{{ urgency(item).label }}</v-chip></td>
                <td>
                  <router-link :to="`/law/${item.document_id}`" class="dash-law-title">{{ item.title }}</router-link>
                  <div class="text-caption text-medium-emphasis">{{ typeTitle(item.law_type) || 'ไม่ระบุประเภท' }} · กำหนด {{ item.due_date ? formatThaiDate(item.due_date) : '-' }}</div>
                </td>
                <td>{{ item.unit_name }}</td>
                <td class="text-center"><v-chip size="small" variant="tonal">{{ item.status || 'ยังไม่ตั้งสถานะ' }}</v-chip></td>
                <td>
                  <span v-if="item.responsible_name">{{ item.responsible_name }}</span>
                  <span v-else class="text-warning font-weight-medium">ยังไม่กำหนด</span>
                </td>
                <td class="text-center">
                  <v-btn
                    v-if="item.has_contact"
                    size="small"
                    variant="tonal"
                    color="admin-primary"
                    class="text-none"
                    prepend-icon="mdi-email-fast-outline"
                    :loading="sendingId === item.document_id"
                    @click="askSend(item)"
                  >ส่งอีเมลเตือน</v-btn>
                  <v-btn
                    v-else
                    size="small"
                    variant="tonal"
                    color="warning"
                    class="text-none"
                    prepend-icon="mdi-account-plus-outline"
                    :to="`/admin/oversight?edit=${encodeURIComponent(item.document_id)}`"
                  >กำหนดผู้รับผิดชอบ</v-btn>
                </td>
              </tr>
              <tr v-if="!queueRows.length">
                <td colspan="6" class="text-center text-medium-emphasis py-6">ไม่มีรายการในกลุ่มนี้</td>
              </tr>
            </tbody>
          </v-table>
        </v-card>

        <!-- กฎหมายที่ต้องจับตา -->
        <v-card v-else-if="key === 'watch'" border rounded="lg" class="pa-4 mb-4">
          <div class="text-subtitle-1 font-weight-bold">กฎหมายที่ต้องจับตา</div>
          <div class="text-body-2 text-medium-emphasis mb-3">
            แยกตาม{{ groupByLabel }} เรียงกลุ่มที่มีปัญหามากที่สุดขึ้นก่อน (เปลี่ยนการแยกกลุ่มได้ที่ "ปรับแต่งแดชบอร์ด")
          </div>
          <v-table density="comfortable" class="dash-table">
            <thead>
              <tr>
                <th>{{ groupByLabel }}</th>
                <th>ทั้งหมด</th>
                <th>เกินกำหนด</th>
                <th>ใกล้ครบกำหนด</th>
                <th>ทันกำหนด</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(group, index) in watchGroups" :key="group.name">
                <td class="font-weight-medium">
                  {{ group.name }}
                  <v-chip v-if="index === 0 && group.overdue" size="x-small" color="error" variant="tonal" class="ml-1">ต้องจับตา</v-chip>
                </td>
                <td class="text-center">{{ group.total }}</td>
                <td class="text-center"><v-chip v-if="group.overdue" size="small" color="error" variant="tonal">{{ group.overdue }}</v-chip><span v-else>0</span></td>
                <td class="text-center"><v-chip v-if="group.soon" size="small" color="warning" variant="tonal">{{ group.soon }}</v-chip><span v-else>0</span></td>
                <td class="dash-table__rate">
                  <div class="d-flex align-center ga-2">
                    <v-progress-linear :model-value="group.rate ?? 0" :color="group.rate === null ? 'grey-lighten-2' : rateTone(group.rate)" height="8" rounded />
                    <span class="text-caption text-medium-emphasis">{{ group.rate === null ? '-' : `${group.rate}%` }}</span>
                  </div>
                </td>
              </tr>
              <tr v-if="!watchGroups.length">
                <td colspan="5" class="text-center text-medium-emphasis py-6">ไม่มีข้อมูล</td>
              </tr>
            </tbody>
          </v-table>
        </v-card>

        <!-- งานค้างอยู่ขั้นตอนไหน -->
        <v-card v-else-if="key === 'pipeline'" border rounded="lg" class="pa-4 mb-4">
          <div class="text-subtitle-1 font-weight-bold">งานค้างอยู่ขั้นตอนไหน</div>
          <div class="text-body-2 text-medium-emphasis mb-3">จำนวนฉบับในแต่ละขั้นตอน กรอบสีแดงคือขั้นตอนที่มีงานเกินกำหนดค้างมากที่สุด</div>
          <div class="dash-pipeline">
            <div v-for="stage in pipeline.stages" :key="stage.label" class="dash-pipeline__stage" :class="{ 'dash-pipeline__stage--hot': stage.hot }">
              <div class="dash-pipeline__num">{{ stage.count }}</div>
              <div class="text-body-2 text-medium-emphasis">{{ stage.label }}</div>
              <div class="dash-pipeline__late">{{ stage.late ? `เกินกำหนด ${stage.late}` : '' }}</div>
            </div>
          </div>
          <div v-if="pipeline.untracked" class="text-body-2 text-medium-emphasis mt-3">
            อีก {{ pipeline.untracked }} ฉบับยังไม่ได้ตั้งสถานะการดำเนินการ จึงไม่อยู่ในขั้นตอนใด
          </div>
        </v-card>

        <!-- แนวโน้ม -->
        <v-card v-else-if="key === 'trend'" border rounded="lg" class="pa-4 mb-4">
          <div class="text-subtitle-1 font-weight-bold">แนวโน้มอัตราทันกำหนดรายเดือน</div>
          <div class="text-body-2 text-medium-emphasis mb-3">
            แต่ละแท่งคือ % ฉบับที่ทำทันกำหนดในเดือนนั้น แท่งแดงคือต่ำกว่าเป้าหมาย {{ prefs.target }}% · ใช้ช่วงเวลาจากตัวกรองด้านบน
          </div>
          <template v-if="trend.some((month) => month.rate !== null)">
            <div class="dash-trend">
              <div v-for="month in trend" :key="month.key" class="dash-trend__col" :title="`${month.base} ฉบับถึงกำหนด`">
                <span class="dash-trend__value">{{ month.rate === null ? '-' : `${month.rate}%` }}</span>
                <div
                  class="dash-trend__bar"
                  :class="{ 'dash-trend__bar--none': month.rate === null, 'dash-trend__bar--low': month.rate !== null && month.rate < prefs.target }"
                  :style="month.rate === null ? undefined : { height: `${Math.max(month.rate, 3)}%` }"
                />
              </div>
            </div>
            <div class="dash-trend__axis">
              <span v-for="month in trend" :key="month.key">{{ month.label }}</span>
            </div>
          </template>
          <div v-else class="text-center text-medium-emphasis py-6">
            ยังไม่มีฉบับที่ประกาศแล้วพร้อมวันครบกำหนดใน{{ periodLabel }} จึงยังแสดงแนวโน้มไม่ได้<br>
            ข้อมูลจะเริ่มขึ้นเมื่อผู้รับผิดชอบบันทึกวันที่ "ประกาศแล้ว" ในหน้าติดตามกำกับดูแล
          </div>
        </v-card>
      </template>

      <v-card v-if="!visibleSections.length" border rounded="lg" class="pa-6 text-center text-medium-emphasis">
        ซ่อนทุกส่วนอยู่ เปิดกลับได้ที่ "ปรับแต่งแดชบอร์ด"
      </v-card>
    </template>

    <v-navigation-drawer v-model="customizeOpen" location="right" temporary width="380">
      <div class="pa-5">
        <div class="text-h6 font-weight-bold text-admin-primary">ปรับแต่งแดชบอร์ด</div>
        <div class="text-body-2 text-medium-emphasis mb-4">ค่าที่เลือกจำไว้ในเบราว์เซอร์นี้ แยกตามผู้ใช้</div>

        <div class="text-subtitle-2 font-weight-bold mb-2">ส่วนที่แสดงและลำดับ</div>
        <div v-for="(sectionKey, index) in prefs.order" :key="sectionKey" class="dash-custom__row">
          <v-checkbox
            :model-value="!prefs.hidden.includes(sectionKey)"
            :label="sectionNames[sectionKey]"
            density="compact"
            hide-details
            color="admin-primary"
            @update:model-value="toggleSection(sectionKey, !!$event)"
          />
          <v-btn icon="mdi-arrow-up" size="small" variant="text" :disabled="index === 0" aria-label="เลื่อนขึ้น" @click="moveSection(index, -1)" />
          <v-btn icon="mdi-arrow-down" size="small" variant="text" :disabled="index === prefs.order.length - 1" aria-label="เลื่อนลง" @click="moveSection(index, 1)" />
        </div>

        <div class="text-subtitle-2 font-weight-bold mt-5 mb-3">ค่าเริ่มต้น</div>
        <v-select v-model="prefs.period" :items="periodOptions.filter((option) => option.value !== 'custom')" label="ช่วงเวลาเมื่อเปิดหน้า" density="compact" variant="outlined" class="mb-3" hide-details />
        <v-select v-model="prefs.soon" :items="soonOptions" label='"ใกล้ครบกำหนด" คือเหลือไม่เกิน' density="compact" variant="outlined" class="mb-3" hide-details />
        <v-text-field v-model.number="prefs.target" type="number" min="0" max="100" step="5" suffix="%" label="เป้าหมายอัตราทันกำหนด" density="compact" variant="outlined" class="mb-3" hide-details />
        <v-select v-model="prefs.groupBy" :items="groupByOptions" label='แยกกลุ่ม "กฎหมายที่ต้องจับตา" ตาม' density="compact" variant="outlined" hide-details />

        <div class="d-flex justify-end ga-2 mt-6">
          <v-btn variant="text" class="text-none" @click="resetPrefs">คืนค่าเริ่มต้น</v-btn>
          <v-btn color="admin-primary" class="text-none" @click="customizeOpen = false">เสร็จ</v-btn>
        </div>
      </div>
    </v-navigation-drawer>

    <v-dialog v-model="sendConfirmOpen" max-width="440">
      <v-card rounded="lg" class="pa-2">
        <v-card-title class="text-h6">ส่งอีเมลเตือนตอนนี้</v-card-title>
        <v-card-text>ส่งอีเมลแจ้งเตือนกำหนดของ "{{ sendTarget?.title }}" ไปยังผู้รับผิดชอบหลักและผู้ประสานงานสำรอง</v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn variant="text" class="text-none" @click="sendConfirmOpen = false">ยกเลิก</v-btn>
          <v-btn color="admin-primary" variant="flat" class="text-none" :loading="!!sendingId" @click="confirmSend">ส่งอีเมล</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </AppShell>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue';
import AppShell from '../../components/shared/AppShell.vue';
import { jsonRequest, sendOversightMail } from '../../api/client';
import { useLookups } from '../../composables/useLookups';
import { useAuthStore } from '../../stores/authStore';
import { useSnackbarStore } from '../../stores/snackbarStore';
import { formatThaiDate } from '../../utils/thaiDate';

interface DashboardItem {
  document_id: string;
  title: string;
  law_type: string;
  law_groups: string[];
  unit_code: string | null;
  unit_name: string;
  status: string | null;
  closed: boolean;
  due_date: string | null;
  due_label: string | null;
  days_left: number | null;
  overdue: boolean;
  in_next_month: boolean;
  next_action_date: string | null;
  next_action_label: string | null;
  published_on: string | null;
  result: 'on_time' | 'late' | null;
  responsible_name: string;
  has_contact: boolean;
}
interface DashboardData {
  as_of: string;
  as_of_label: string;
  next_month: string;
  next_month_label: string;
  reminder_days: number[];
  statuses: string[];
  items: DashboardItem[];
}

type SectionKey = 'brief' | 'kpis' | 'owners' | 'queue' | 'watch' | 'pipeline' | 'trend';
type PeriodKey = '12m' | 'fy' | 'q' | 'custom';
type QueueTab = 'all' | 'overdue' | 'soon' | 'next' | 'noOwner';
type GroupBy = 'type' | 'group' | 'unit';
interface Prefs {
  order: SectionKey[];
  hidden: SectionKey[];
  period: Exclude<PeriodKey, 'custom'>;
  soon: number;
  target: number;
  groupBy: GroupBy;
}

const SECTION_KEYS: SectionKey[] = ['brief', 'kpis', 'owners', 'queue', 'watch', 'pipeline', 'trend'];
const sectionNames: Record<SectionKey, string> = {
  brief: 'สรุปวันนี้',
  kpis: 'ตัวเลขหลัก 3 ตัว',
  owners: 'เตือนเมื่อยังไม่มีผู้รับผิดชอบ',
  queue: 'รายการที่ต้องเร่งแก้ไข',
  watch: 'กฎหมายที่ต้องจับตา',
  pipeline: 'งานค้างอยู่ขั้นตอนไหน',
  trend: 'แนวโน้มอัตราทันกำหนดรายเดือน',
};
const defaultPrefs = (): Prefs => ({ order: [...SECTION_KEYS], hidden: [], period: '12m', soon: 30, target: 80, groupBy: 'type' });
const MONTH_SHORT = ['ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
const TREND_MAX_MONTHS = 36;

const periodOptions: { title: string; value: PeriodKey }[] = [
  { title: '12 เดือนล่าสุด', value: '12m' },
  { title: 'ปีงบประมาณปัจจุบัน', value: 'fy' },
  { title: 'ไตรมาสนี้', value: 'q' },
  { title: 'กำหนดเอง', value: 'custom' },
];
const soonOptions = [7, 14, 30].map((days) => ({ title: `${days} วัน`, value: days }));
const groupByOptions: { title: string; value: GroupBy }[] = [
  { title: 'ประเภทกฎหมาย', value: 'type' },
  { title: 'หมวดกฎหมาย', value: 'group' },
  { title: 'หน่วยงาน', value: 'unit' },
];
const queueTabs: { label: string; value: QueueTab }[] = [
  { label: 'ทั้งหมด', value: 'all' },
  { label: 'เกินกำหนด', value: 'overdue' },
  { label: 'ใกล้ครบกำหนด', value: 'soon' },
  { label: 'เดือนหน้า', value: 'next' },
  { label: 'ไม่มีผู้รับผิดชอบ', value: 'noOwner' },
];

const auth = useAuthStore();
const snackbar = useSnackbarStore();
const lookups = useLookups();

const data = ref<DashboardData | null>(null);
const loading = ref(false);
const errorMessage = ref('');
const customizeOpen = ref(false);
const queueTab = ref<QueueTab>('all');
const sendConfirmOpen = ref(false);
const sendTarget = ref<DashboardItem | null>(null);
const sendingId = ref<string | null>(null);

const prefsKey = computed(() => `lawspace.dashboard.prefs.v1:${auth.user?.username ?? 'guest'}`);
const prefs = reactive<Prefs>(readPrefs());
const period = ref<PeriodKey>(prefs.period);
const customFrom = ref('');
const customTo = ref('');
const filterUnit = ref<string | null>(null);
const filterType = ref<string | null>(null);
const filterGroup = ref<string | null>(null);

function readPrefs(): Prefs {
  const base = defaultPrefs();
  try {
    const stored = JSON.parse(localStorage.getItem(`lawspace.dashboard.prefs.v1:${useAuthStore().user?.username ?? 'guest'}`) ?? 'null') as Partial<Prefs> | null;
    if (!stored) return base;
    const order = (stored.order ?? []).filter((key): key is SectionKey => SECTION_KEYS.includes(key as SectionKey));
    return {
      order: [...order, ...SECTION_KEYS.filter((key) => !order.includes(key))],
      hidden: (stored.hidden ?? []).filter((key): key is SectionKey => SECTION_KEYS.includes(key as SectionKey)),
      period: ['12m', 'fy', 'q'].includes(stored.period ?? '') ? stored.period as Prefs['period'] : base.period,
      soon: [7, 14, 30].includes(Number(stored.soon)) ? Number(stored.soon) : base.soon,
      target: Number.isFinite(Number(stored.target)) ? Math.min(100, Math.max(0, Number(stored.target))) : base.target,
      groupBy: ['type', 'group', 'unit'].includes(stored.groupBy ?? '') ? stored.groupBy as GroupBy : base.groupBy,
    };
  } catch {
    return base;
  }
}

watch(prefs, () => {
  try {
    localStorage.setItem(prefsKey.value, JSON.stringify(prefs));
  } catch {
    // Storage full or disabled: the layout still works for this visit.
  }
}, { deep: true });
watch(() => prefs.period, (value) => { period.value = value; });

function toggleSection(key: SectionKey, show: boolean): void {
  prefs.hidden = show ? prefs.hidden.filter((entry) => entry !== key) : [...prefs.hidden, key];
}
function moveSection(index: number, step: number): void {
  const next = [...prefs.order];
  const [moved] = next.splice(index, 1);
  next.splice(index + step, 0, moved);
  prefs.order = next;
}
function resetPrefs(): void {
  Object.assign(prefs, defaultPrefs());
}
function resetFilters(): void {
  period.value = prefs.period;
  customFrom.value = '';
  customTo.value = '';
  filterUnit.value = null;
  filterType.value = null;
  filterGroup.value = null;
}

async function load(): Promise<void> {
  loading.value = true;
  errorMessage.value = '';
  try {
    const [payload] = await Promise.all([
      jsonRequest<DashboardData>('/api/dashboard/executive'),
      lookups.load().catch(() => undefined),
    ]);
    data.value = payload;
  } catch (error) {
    errorMessage.value = error instanceof Error && /[ก-๙]/.test(error.message) ? error.message : 'โหลดข้อมูลไม่สำเร็จ กรุณาลองใหม่';
  } finally {
    loading.value = false;
  }
}
onMounted(load);

// --- Lookup labels -----------------------------------------------------
const typeTitles = computed(() => new Map(lookups.documentTypesAll.value.map((option) => [option.value, option.title])));
const groupTitles = computed(() => new Map(lookups.lawGroupsAll.value.map((option) => [option.value, option.title])));
function typeTitle(code: string): string {
  return code ? typeTitles.value.get(code) ?? code : '';
}
function groupTitle(code: string): string {
  return groupTitles.value.get(code) ?? code;
}

// --- Filters -----------------------------------------------------------
const items = computed(() => data.value?.items ?? []);
const asOfMonth = computed(() => (data.value?.as_of ?? '').slice(0, 7));
function sortedTitles(values: string[], label: (value: string) => string): { title: string; value: string }[] {
  return [...new Set(values.filter(Boolean))]
    .map((value) => ({ title: label(value), value }))
    .sort((a, b) => a.title.localeCompare(b.title, 'th'));
}
const unitOptions = computed(() => sortedTitles(items.value.map((item) => item.unit_name), (value) => value));
const typeOptions = computed(() => sortedTitles(items.value.map((item) => item.law_type), typeTitle));
const groupOptions = computed(() => sortedTitles(items.value.flatMap((item) => item.law_groups), groupTitle));

const filtered = computed(() => items.value.filter((item) => (
  (!filterUnit.value || item.unit_name === filterUnit.value)
  && (!filterType.value || item.law_type === filterType.value)
  && (!filterGroup.value || item.law_groups.includes(filterGroup.value))
)));

function addMonths(month: string, delta: number): string {
  const [year, mon] = month.split('-').map(Number);
  const date = new Date(year, mon - 1 + delta, 1);
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
}
const range = computed<[string, string]>(() => {
  const now = asOfMonth.value || new Date().toISOString().slice(0, 7);
  const [year, month] = now.split('-').map(Number);
  if (period.value === 'fy') {
    const startYear = month >= 10 ? year : year - 1;
    return [`${startYear}-10`, `${startYear + 1}-09`];
  }
  if (period.value === 'q') {
    const start = `${year}-${String(Math.floor((month - 1) / 3) * 3 + 1).padStart(2, '0')}`;
    return [start, addMonths(start, 2)];
  }
  if (period.value === 'custom' && customFrom.value && customTo.value && customFrom.value <= customTo.value) {
    const from = customFrom.value < addMonths(customTo.value, -(TREND_MAX_MONTHS - 1)) ? addMonths(customTo.value, -(TREND_MAX_MONTHS - 1)) : customFrom.value;
    return [from, customTo.value];
  }
  return [addMonths(now, -11), now];
});
function thaiMonth(month: string): string {
  const [year, mon] = month.split('-').map(Number);
  return `${MONTH_SHORT[mon - 1]} ${year + 543}`;
}
const periodLabel = computed(() => {
  const [from, to] = range.value;
  if (period.value === 'fy') return `ปีงบประมาณ ${Number(to.slice(0, 4)) + 543}`;
  return `ช่วง ${thaiMonth(from)} – ${thaiMonth(to)}`;
});
function inRange(date: string | null): boolean {
  if (!date) return false;
  const month = date.slice(0, 7);
  return month >= range.value[0] && month <= range.value[1];
}

// --- Stats -------------------------------------------------------------
function isSoon(item: DashboardItem): boolean {
  return !item.closed && item.days_left !== null && item.days_left >= 0 && item.days_left <= prefs.soon;
}
function complianceOf(rows: DashboardItem[]): { onTime: number; late: number; overdueInRange: number; base: number; rate: number | null } {
  const onTime = rows.filter((item) => item.result === 'on_time' && inRange(item.published_on)).length;
  const late = rows.filter((item) => item.result === 'late' && inRange(item.published_on)).length;
  const overdueInRange = rows.filter((item) => item.overdue && inRange(item.due_date)).length;
  const base = onTime + late + overdueInRange;
  return { onTime, late, overdueInRange, base, rate: base ? Math.round((onTime / base) * 100) : null };
}
const stats = computed(() => {
  const rows = filtered.value;
  const overdue = rows.filter((item) => item.overdue);
  const soon = rows.filter(isSoon);
  const next = rows.filter((item) => item.in_next_month);
  const noOwner = rows.filter((item) => (item.overdue || isSoon(item) || item.in_next_month) && !item.has_contact);
  return { ...complianceOf(rows), overdue, soon, next, noOwner };
});
function rateTone(rate: number | null): string {
  if (rate === null) return 'medium-emphasis';
  if (rate >= prefs.target) return 'success';
  return rate >= prefs.target - 20 ? 'warning' : 'error';
}

const briefItems = computed(() => {
  const units = [...new Set(stats.value.overdue.map((item) => item.unit_name))];
  return [
    { label: 'ฉบับเกินกำหนด', sub: units.join(', '), count: stats.value.overdue.length, tone: 'red', tab: 'overdue' as QueueTab },
    { label: 'ฉบับใกล้ครบกำหนด', sub: `ภายใน ${prefs.soon} วัน`, count: stats.value.soon.length, tone: 'amber', tab: 'soon' as QueueTab },
    { label: 'ฉบับต้องทำเดือนหน้า', sub: data.value?.next_month_label ?? '', count: stats.value.next.length, tone: 'amber', tab: 'next' as QueueTab },
    { label: 'ฉบับยังไม่มีผู้รับผิดชอบ', sub: 'ระบบส่งอีเมลเตือนไม่ได้', count: stats.value.noOwner.length, tone: 'amber', tab: 'noOwner' as QueueTab },
  ];
});

// --- Queue -------------------------------------------------------------
const queueLists = computed<Record<QueueTab, DashboardItem[]>>(() => {
  const { overdue, soon, next, noOwner } = stats.value;
  const seen = new Set<string>();
  const all = [...overdue, ...soon, ...next].filter((item) => !seen.has(item.document_id) && seen.add(item.document_id));
  return { all, overdue, soon, next, noOwner };
});
const queueRows = computed(() => [...queueLists.value[queueTab.value]]
  .sort((a, b) => (a.days_left ?? Number.MAX_SAFE_INTEGER) - (b.days_left ?? Number.MAX_SAFE_INTEGER)));
function urgency(item: DashboardItem): { label: string; color: string } {
  if (item.overdue && item.days_left !== null) return { label: `เกิน ${Math.abs(item.days_left)} วัน`, color: 'error' };
  if (isSoon(item) && item.days_left !== null) return { label: item.days_left === 0 ? 'ครบกำหนดวันนี้' : `เหลือ ${item.days_left} วัน`, color: 'warning' };
  if (item.in_next_month) return { label: 'เดือนหน้า', color: 'admin-primary' };
  return { label: '-', color: 'grey' };
}
async function jumpToQueue(tab: QueueTab): Promise<void> {
  queueTab.value = tab;
  if (prefs.hidden.includes('queue')) toggleSection('queue', true);
  await nextTick();
  document.getElementById('dash-queue')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function askSend(item: DashboardItem): void {
  sendTarget.value = item;
  sendConfirmOpen.value = true;
}
async function confirmSend(): Promise<void> {
  const target = sendTarget.value;
  if (!target) return;
  sendingId.value = target.document_id;
  try {
    const result = await sendOversightMail(target.document_id);
    sendConfirmOpen.value = false;
    sendTarget.value = null;
    if (result.sent > 0) snackbar.success(`ส่งอีเมลแล้ว ${result.sent.toLocaleString('th-TH')} ฉบับ`);
    else snackbar.info('ไม่มีกำหนดที่ส่งได้สำหรับกฎหมายนี้');
  } catch (error) {
    snackbar.error(error instanceof Error && /[ก-๙]/.test(error.message) ? error.message : 'ส่งอีเมลไม่สำเร็จ');
  } finally {
    sendingId.value = null;
  }
}

// --- Watch list --------------------------------------------------------
const groupByLabel = computed(() => groupByOptions.find((option) => option.value === prefs.groupBy)?.title ?? '');
const watchGroups = computed(() => {
  const groups = new Map<string, DashboardItem[]>();
  for (const item of filtered.value) {
    const keys = prefs.groupBy === 'type'
      ? [typeTitle(item.law_type) || 'ไม่ระบุประเภท']
      : prefs.groupBy === 'unit'
        ? [item.unit_name]
        : (item.law_groups.length ? item.law_groups.map(groupTitle) : ['ไม่ระบุหมวด']);
    for (const key of keys) groups.set(key, [...(groups.get(key) ?? []), item]);
  }
  return [...groups.entries()]
    .map(([name, rows]) => ({
      name,
      total: rows.length,
      overdue: rows.filter((item) => item.overdue).length,
      soon: rows.filter(isSoon).length,
      rate: complianceOf(rows).rate,
    }))
    .sort((a, b) => (b.overdue * 3 + b.soon) - (a.overdue * 3 + a.soon) || b.total - a.total);
});

// --- Pipeline ----------------------------------------------------------
const pipeline = computed(() => {
  const counts = (data.value?.statuses ?? []).map((label) => {
    const rows = filtered.value.filter((item) => item.status === label);
    return { label, count: rows.length, late: rows.filter((item) => item.overdue).length, hot: false };
  });
  const maxLate = Math.max(0, ...counts.map((stage) => stage.late));
  for (const stage of counts) stage.hot = maxLate > 0 && stage.late === maxLate;
  return { stages: counts, untracked: filtered.value.filter((item) => !item.status).length };
});

// --- Trend -------------------------------------------------------------
const trend = computed(() => {
  const months: string[] = [];
  for (let month = range.value[0]; month <= range.value[1] && months.length < TREND_MAX_MONTHS; month = addMonths(month, 1)) {
    months.push(month);
  }
  return months.map((month) => {
    let onTime = 0;
    let base = 0;
    for (const item of filtered.value) {
      if (item.result && item.published_on?.slice(0, 7) === month) {
        base += 1;
        if (item.result === 'on_time') onTime += 1;
      } else if (item.overdue && item.due_date?.slice(0, 7) === month) {
        base += 1;
      }
    }
    const [year, mon] = month.split('-').map(Number);
    return { key: month, label: `${MONTH_SHORT[mon - 1]} ${String(year + 543).slice(2)}`, base, rate: base ? Math.round((onTime / base) * 100) : null };
  });
});

const visibleSections = computed(() => prefs.order.filter((key) => !prefs.hidden.includes(key)));
</script>

<style scoped>
.dash-filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px;
}
.dash-filters > .v-input {
  flex: 1 1 180px;
  max-width: 260px;
}
.dash-filters__period {
  max-width: 220px;
}
.dash-filters__reset {
  margin-left: auto;
}

.dash-brief {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  gap: 8px;
}
.dash-brief__item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 12px;
  border-radius: 10px;
  border: 1px solid transparent;
  background: #f8fafc;
  color: inherit;
  font: inherit;
  text-align: left;
}
button.dash-brief__item {
  cursor: pointer;
}
button.dash-brief__item:hover,
button.dash-brief__item:focus-visible {
  border-color: #e2e8f0;
  background: #f1f5f9;
}
.dash-brief__dot {
  flex: none;
  width: 8px;
  height: 8px;
  border-radius: 99px;
  background: #94a3b8;
}
.dash-brief__num {
  min-width: 18px;
  font-size: 1.25rem;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  color: #64748b;
}
.dash-brief__text {
  font-size: 0.875rem;
  line-height: 1.35;
}
.dash-brief__text small {
  display: block;
  font-size: 0.75rem;
  color: #64748b;
}
.dash-brief__item--red .dash-brief__dot { background: rgb(var(--v-theme-error)); }
.dash-brief__item--red .dash-brief__num { color: rgb(var(--v-theme-error)); }
.dash-brief__item--amber .dash-brief__dot { background: #d97706; }
.dash-brief__item--amber .dash-brief__num { color: #b45309; }

.dash-kpi__value {
  font-size: 2.5rem;
  font-weight: 700;
  line-height: 1.2;
  font-variant-numeric: tabular-nums;
  margin: 4px 0;
}
.dash-kpi__value small {
  margin-left: 4px;
  font-size: 1rem;
  font-weight: 500;
  color: #64748b;
}

.dash-owner-alert :deep(.v-alert__prepend) {
  align-self: center;
}

.dash-tabs :deep(.v-slide-group__content) {
  gap: 8px;
}
.dash-tab {
  height: 36px !important;
  margin: 0 !important;
  padding: 0 14px !important;
  border-color: #d9e0ea !important;
  color: #334155 !important;
  font-weight: 600;
}
.dash-tab__count {
  margin-left: 8px;
  min-width: 22px;
  padding: 0 6px;
  border-radius: 999px;
  background: #eef2f7;
  color: #475569;
  font-size: 0.75rem;
  line-height: 20px;
  text-align: center;
}
.dash-tab--active {
  background: rgb(var(--v-theme-admin-primary)) !important;
  border-color: rgb(var(--v-theme-admin-primary)) !important;
  color: #fff !important;
}
.dash-tab--active .dash-tab__count {
  background: rgba(255, 255, 255, 0.22);
  color: #fff;
}

.dash-table :deep(thead th) {
  text-align: center !important;
}
.dash-table :deep(tbody tr) {
  height: 60px;
}
.dash-table :deep(tbody td) {
  padding-block: 10px !important;
}
.dash-table__rate {
  min-width: 180px;
}
.dash-law-title {
  color: rgb(var(--v-theme-admin-primary));
  font-weight: 600;
  text-decoration: none;
  overflow-wrap: anywhere;
}
.dash-law-title:hover {
  text-decoration: underline;
}

.dash-pipeline {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: 8px;
}
.dash-pipeline__stage {
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 10px 12px;
}
.dash-pipeline__stage--hot {
  border-color: #fecaca;
  background: #fef2f2;
}
.dash-pipeline__num {
  font-size: 1.6rem;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
}
.dash-pipeline__late {
  min-height: 18px;
  font-size: 0.75rem;
  font-weight: 600;
  color: rgb(var(--v-theme-error));
}

.dash-trend {
  display: flex;
  align-items: flex-end;
  gap: 6px;
  height: 160px;
  padding: 8px 4px 0;
  border-bottom: 1px solid #e2e8f0;
}
.dash-trend__col {
  flex: 1;
  height: 100%;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: flex-end;
}
.dash-trend__value {
  margin-bottom: 3px;
  font-size: 0.7rem;
  color: #64748b;
  font-variant-numeric: tabular-nums;
}
.dash-trend__bar {
  width: 100%;
  max-width: 30px;
  border-radius: 6px 6px 0 0;
  background: rgb(var(--v-theme-admin-primary));
}
.dash-trend__bar--low {
  background: rgb(var(--v-theme-error));
}
.dash-trend__bar--none {
  height: 8px;
  background: repeating-linear-gradient(45deg, #e2e8f0, #e2e8f0 3px, #f8fafc 3px, #f8fafc 6px);
}
.dash-trend__axis {
  display: flex;
  gap: 6px;
  padding: 4px 4px 0;
}
.dash-trend__axis span {
  flex: 1;
  text-align: center;
  font-size: 0.7rem;
  color: #64748b;
}

.dash-custom__row {
  display: flex;
  align-items: center;
  gap: 2px;
  padding: 2px 6px;
  margin-bottom: 6px;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
}
.dash-custom__row .v-checkbox {
  flex: 1;
}
</style>
