import Swal from 'sweetalert2';
import { fetchActiveChildren, type ActiveChildLaw } from '../api/client';

export const activeChildrenDialogClass = {
  popup: 'swal-law-notice',
  title: 'swal-law-notice__title',
  htmlContainer: 'swal-law-notice__body',
  actions: 'swal-law-notice__actions',
  confirmButton: 'swal-law-notice__confirm',
  cancelButton: 'swal-law-notice__cancel',
  icon: 'swal-law-notice__icon',
};

export function relationsGraphPath(documentId: string): string {
  return `/admin/show-relations/${encodeURIComponent(documentId)}`;
}

export function summarizeActiveChildrenByType(
  children: ActiveChildLaw[],
  typeLabel: (value: string | null | undefined) => string,
): Array<{ label: string; count: number }> {
  const counts = new Map<string, number>();

  for (const child of children) {
    const raw = (child.law_type ?? '').trim();
    const label = raw === '' ? 'ไม่ระบุประเภท' : (typeLabel(raw) || raw);
    counts.set(label, (counts.get(label) ?? 0) + 1);
  }

  return [...counts.entries()].map(([label, count]) => ({ label, count }));
}

function escapeHtml(value: string): string {
  return value
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;');
}

export function activeChildrenSummaryHtml(
  documentId: string,
  children: ActiveChildLaw[],
  typeLabel: (value: string | null | undefined) => string,
  lead: string,
): string {
  const rows = summarizeActiveChildrenByType(children, typeLabel)
    .map((group) => (
      `<tr><td>${escapeHtml(group.label)}</td><td>${group.count.toLocaleString('th-TH')} ฉบับ</td></tr>`
    ))
    .join('');
  const href = escapeHtml(relationsGraphPath(documentId));

  return [
    `<p class="swal-law-notice__lead">${escapeHtml(lead)}</p>`,
    '<table class="swal-law-notice__table">',
    '<thead><tr><th>ประเภทกฎหมายลูก</th><th>จำนวน</th></tr></thead>',
    `<tbody>${rows}</tbody>`,
    '</table>',
    `<p class="swal-law-notice__footer">รวม ${children.length.toLocaleString('th-TH')} ฉบับ</p>`,
    `<p class="swal-law-notice__link-wrap"><a class="swal-law-notice__link" href="${href}" target="_blank" rel="noopener">เปิดหน้าแสดงความสัมพันธ์เพื่อดูรายละเอียด</a></p>`,
  ].join('');
}

export async function warnActiveChildrenBeforeDelete(
  documentId: string,
  typeLabel: (value: string | null | undefined) => string,
  onChecked?: () => void,
): Promise<boolean> {
  try {
    const response = await fetchActiveChildren(documentId);
    onChecked?.();
    if (response.count === 0) {
      return true;
    }

    await Swal.fire({
      icon: 'warning',
      title: ' แจ้งเพื่อทราบ',
      html: activeChildrenSummaryHtml(
        documentId,
        response.children,
        typeLabel,
        'เอกสารฉบับนี้มีกฎหมายลำดับรองที่ยังมีผลบังคับใช้ จึงยังไม่อนุญาตให้ยกเลิก',
      ),
      confirmButtonText: 'รับทราบ',
      buttonsStyling: false,
      customClass: activeChildrenDialogClass,
      width: 520,
    });

    return false;
  } catch {
    onChecked?.();
    return true;
  }
}
