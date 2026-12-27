import type {
  ComposeState,
  DocumentBlock,
  DocumentListItem,
  DocumentStatus,
  ExportResponse,
  LayoutPatch,
  LawMeta,
  LawRelation,
  PreviewData,
  ReprocessResponse,
  ReportFilters,
  ReportSummary,
  ReviewDocument,
  ReviewedTable,
  ScanExtractionMode,
  UpdateDocumentReviewResponse,
  UploadResponse,
  WorkflowProgressResponse,
  PageMargins,
} from '../types/document';
import type { LawSearchFacets, LawSearchParams, LawSearchResponse, LawSuggestParams, LawSuggestResponse } from '../types/lawSearch';
import type { PermissionDirectoryResponse, PermissionGroup, UpsertPermissionGroupPayload } from '../types/permission';
import type { OversightSummary, OversightUpdatePayload, OversightItem, OversightMailSettings, OversightMailSavePayload, OversightMailSendResult, OversightMailHistoryItem, OversightNotice } from '../types/oversight';
import type { VersionChain } from '../types/versionChain';
import type { AuditLogResponse } from '../types/auditLog';

type ApiErrorPayload = {
  message?: string;
  error?: string;
  errors?: Record<string, string[]>;
  restart?: boolean;
};

export type ApiRequestError = Error & {
  status?: number;
  errors?: Record<string, string[]>;
  restart?: boolean;
};

export type SelectableOption = {
  title: string;
  value: string;
  subtitle?: string;
  code?: string;
};

export type LawStatusRole = 'in_force' | 'repealed' | 'draft' | null;

export type LawStatusOption = SelectableOption & {
  code: string;
  color: 'success' | 'error' | 'grey' | 'info' | 'warning' | null;
  role: LawStatusRole;
};

export type LawSource = 'internal' | 'external';

export type DocumentTypeOption = SelectableOption & {
  code: string;
  family_code: string;
  is_primary?: boolean;
  has_subtypes?: boolean;
  source: LawSource;
  sort_order?: number;
};

export type LawFamilyOption = SelectableOption & {
  has_subtypes?: boolean;
  code: string;
  source: LawSource;
  color: string;
  sort_order: number;
};

export type LegalStructureOption = SelectableOption & {
  code: string;
  family_codes: string[];
  file_types: Array<'word' | 'pdf'>;
  is_head: boolean;
  counts_as_section: boolean;
  is_required: boolean;
  color: string;
  export_key: string;
  sort_order: number;
};

export type LookupData = {
  document_types: DocumentTypeOption[];
  document_types_all?: DocumentTypeOption[];
  law_families: LawFamilyOption[];
  law_families_all?: LawFamilyOption[];
  statuses: LawStatusOption[];
  statuses_all?: LawStatusOption[];
  change_status_types: (SelectableOption & { source?: string; has_details?: boolean; role?: string })[];
  change_status_types_all?: (SelectableOption & { source?: string; has_details?: boolean; role?: string })[];
  change_status_details: (SelectableOption & { source?: string; role?: string; color?: string | null; icon?: string | null })[];
  change_status_details_all?: (SelectableOption & { source?: string; role?: string; color?: string | null; icon?: string | null })[];
  agencies: SelectableOption[];
  law_groups: (SelectableOption & { code: string; sort_order?: number })[];
  law_groups_all?: (SelectableOption & { code: string; sort_order?: number })[];
  legal_structures?: LegalStructureOption[];
  legal_structures_all?: LegalStructureOption[];
  law_sources: SelectableOption[];
};

function actorHeaders(): Record<string, string> {
  if (typeof localStorage === 'undefined') return {};
  try {
    const raw = localStorage.getItem('elaw_mock_auth');
    if (!raw) return {};
    const user = JSON.parse(raw) as { name?: string; role?: string };
    const headers: Record<string, string> = {};
    if (user.name) headers['X-Actor-Name'] = encodeURIComponent(user.name);
    if (user.role) headers['X-Actor-Role'] = encodeURIComponent(user.role);
    return headers;
  } catch {
    return {};
  }
}

const SAFE_METHODS = new Set(['GET', 'HEAD', 'OPTIONS']);

let unauthorizedHandler: (() => Promise<boolean>) | null = null;
let sessionActivityHandler: (() => void) | null = null;
let csrfPending: Promise<void> | null = null;

/** Wait for reauthentication after a non-auth API returns 401. */
export function setUnauthorizedHandler(handler: (() => Promise<boolean>) | null): void {
  unauthorizedHandler = handler;
}

export function setSessionActivityHandler(handler: (() => void) | null): void {
  sessionActivityHandler = handler;
}

function readXsrfToken(): string {
  const match = /(?:^|;\s*)XSRF-TOKEN=([^;]+)/.exec(document.cookie);
  return match ? decodeURIComponent(match[1]) : '';
}

/** Makes sure the XSRF-TOKEN cookie exists (Sanctum SPA CSRF cookie). */
export async function ensureCsrfCookie(force = false): Promise<void> {
  if (!force && readXsrfToken() !== '') return;
  csrfPending ??= fetch('/sanctum/csrf-cookie', { credentials: 'include', headers: { Accept: 'application/json' } })
    .then(() => undefined)
    .finally(() => {
      csrfPending = null;
    });
  await csrfPending;
}

/** Headers a state-changing same-origin request needs: X-XSRF-TOKEN from the cookie. */
export async function csrfHeaders(method: string): Promise<Record<string, string>> {
  if (SAFE_METHODS.has(method.toUpperCase())) return {};
  await ensureCsrfCookie();
  const token = readXsrfToken();
  return token ? { 'X-XSRF-TOKEN': token } : {};
}

// Multiple workspaces load status, review and versions together.
const readDeniedDialogs = new Map<string, Promise<void>>();
async function documentReadDenied(url: string, message: string): Promise<void> {
  const documentId = /^\/api\/(?:public\/)?documents\/([^/?]+)/.exec(new URL(url, window.location.origin).pathname)?.[1] ?? '';
  const existing = readDeniedDialogs.get(documentId);
  if (existing) return existing;
  const pending = (async () => {
    const { router } = await import('../router');
    const current = router.currentRoute.value;
    const isCurrentDocument = documentId && decodeURIComponent(documentId) === current.params.documentId;
    const { alertError } = await import('../components/master/masterDialogs');
    await alertError(message);
    if (isCurrentDocument && router.currentRoute.value.fullPath === current.fullPath) {
      await router.replace(current.path.startsWith('/law/') ? '/database' : '/admin/laws');
    }
  })().finally(() => { readDeniedDialogs.delete(documentId); });
  readDeniedDialogs.set(documentId, pending);
  return pending;
}

export function documentReadUrl(path: string): string {
  const publicPage = !/^\/(admin|documents)(\/|$)/.test(window.location.pathname);
  return publicPage ? path.replace(/^\/api\/documents\//, '/api/public/documents/') : path;
}

export async function jsonRequest<T>(input: RequestInfo, init?: RequestInit): Promise<T> {
  const isFormData = init?.body instanceof FormData;
  const method = (init?.method ?? 'GET').toUpperCase();
  const url = typeof input === 'string' ? input : input instanceof Request ? input.url : String(input);

  const requestInput = method === 'GET' && typeof input === 'string' ? documentReadUrl(input) : input;
  const send = async (): Promise<Response> => fetch(requestInput, {
    credentials: 'include',
    ...init,
    headers: {
      Accept: 'application/json',
      ...(isFormData ? {} : { 'Content-Type': 'application/json' }),
      ...actorHeaders(),
      ...(await csrfHeaders(method)),
      ...(init?.headers ?? {}),
    },
  });

  let response = await send();
  if (response.status === 419) {
    await ensureCsrfCookie(true);
    response = await send();
  }

  if (response.status === 401 && !url.startsWith('/api/auth/')) {
    const resumed = await unauthorizedHandler?.() ?? false;
    // Never replay writes/uploads without server-side idempotency support.
    if (resumed && SAFE_METHODS.has(method)) response = await send();
    else if (resumed) {
      const error = new Error('เข้าสู่ระบบแล้ว กรุณากดบันทึกอีกครั้ง') as ApiRequestError;
      error.status = 401;
      throw error;
    }
  }

  if (!response.ok) {
    const fallback = `HTTP ${response.status}`;
    let payload: ApiErrorPayload | null = null;

    try {
      payload = (await response.json()) as ApiErrorPayload;
    } catch {
      payload = null;
    }

    const firstValidationError = payload?.errors
      ? Object.values(payload.errors).flat()[0]
      : undefined;

    const error = new Error(firstValidationError ?? payload?.message ?? payload?.error ?? fallback) as ApiRequestError;
    error.status = response.status;
    error.errors = payload?.errors;
    error.restart = payload?.restart === true;

    if (response.status === 403) {
      if (method === 'GET' && /^\/api\/(?:public\/)?documents\//.test(new URL(url, window.location.origin).pathname)) {
        await documentReadDenied(url, error.message);
      } else {
        const { alertError } = await import('../components/master/masterDialogs');
        await alertError(error.message);
      }
    }
    throw error;
  }

  if (!url.startsWith('/api/auth/')) sessionActivityHandler?.();
  if (response.status === 204) return undefined as T;

  return (await response.json()) as T;
}

export async function uploadDocument(
  file: File,
  scanExtractionMode: ScanExtractionMode = 'gemini',
  extractionEngine: 'standard' | 'fast' = 'standard',
  opts: { documentType?: 'new' | 'old'; source?: string; lawType?: string; ownerUnitCode?: string } = {},
): Promise<UploadResponse> {
  const form = new FormData();
  form.append('file', file);
  form.append('scan_extraction_mode', scanExtractionMode);
  form.append('extraction_engine', extractionEngine);
  if (opts.documentType) form.append('document_type', opts.documentType);
  if (opts.source) form.append('source', opts.source);
  if (opts.ownerUnitCode) form.append('owner_unit_code', opts.ownerUnitCode);
  if (opts.lawType) form.append('law_type', opts.lawType);

  return jsonRequest<UploadResponse>('/api/documents', {
    method: 'POST',
    body: form,
  });
}

export function documentFileUrl(documentId: string): string {
  return documentReadUrl(`/api/documents/${documentId}/file`);
}

export function documentFileDownloadUrl(documentId: string): string {
  return documentReadUrl(`/api/documents/${encodeURIComponent(documentId)}/file?download=1`);
}

export function relatedDocumentFileUrl(documentId: string, targetDocumentId: string): string {
  return documentReadUrl(`/api/documents/${encodeURIComponent(documentId)}/related/${encodeURIComponent(targetDocumentId)}/file?download=1`);
}

export interface ActiveChildLaw {
  document_id: string;
  title: string;
  meta_status?: string | null;
  published_date?: string | null;
  law_type?: string | null;
}

export function fetchActiveChildren(documentId: string): Promise<{ document_id: string; count: number; children: ActiveChildLaw[] }> {
  return jsonRequest(`/api/documents/${encodeURIComponent(documentId)}/active-children`);
}

export function relatedDocumentsZipUrl(documentId: string): string {
  return documentReadUrl(`/api/documents/${encodeURIComponent(documentId)}/related-download.zip`);
}

export function fetchStatus(documentId: string): Promise<DocumentStatus> {
  return jsonRequest<DocumentStatus>(`/api/documents/${documentId}`);
}

export function fetchReview(documentId: string): Promise<ReviewDocument> {
  return jsonRequest<ReviewDocument>(`/api/documents/${documentId}/review`);
}

export function fetchIncomingRelationDocumentIds(documentId: string): Promise<string[]> {
  return jsonRequest<{ document_ids?: string[] }>(
    `/api/documents/${encodeURIComponent(documentId)}/incoming-relations`,
  ).then((payload) => (payload.document_ids ?? []).map((id) => id.trim()).filter(Boolean));
}

export function fetchPreview(documentId: string): Promise<PreviewData> {
  return jsonRequest<PreviewData>(`/api/documents/${documentId}/preview`);
}

export function getLookups(): Promise<LookupData> {
  return jsonRequest<LookupData>('/api/lookups');
}

export function getDocumentVersions(documentId: string): Promise<VersionChain> {
  return jsonRequest<VersionChain>(`/api/documents/${encodeURIComponent(documentId)}/versions`);
}

export function saveDocumentReview(
  documentId: string,
  payload: {
    draft_html?: string;
    approved_by?: string;
    notes?: string;
    reset_to_generated?: boolean;
    page_margins?: Partial<PageMargins>;
    law_meta?: Partial<LawMeta>;
    relations?: LawRelation[];
  },
): Promise<UpdateDocumentReviewResponse> {
  return jsonRequest<UpdateDocumentReviewResponse>(`/api/documents/${documentId}/document-review`, {
    method: 'PUT',
    body: JSON.stringify(payload),
  });
}

export function updateWorkflowProgress(
  documentId: string,
  completedStep: number,
): Promise<WorkflowProgressResponse> {
  return jsonRequest<WorkflowProgressResponse>(`/api/documents/${documentId}/workflow-progress`, {
    method: 'PATCH',
    body: JSON.stringify({ completed_step: completedStep }),
  });
}

export function updateComposeState(
  documentId: string,
  payload: Partial<ComposeState>,
): Promise<UpdateDocumentReviewResponse> {
  return jsonRequest<UpdateDocumentReviewResponse>(`/api/documents/${documentId}/document-review`, {
    method: 'PUT',
    body: JSON.stringify(payload),
  });
}

export function patchBlock(
  documentId: string,
  blockId: string,
  payload: {
    page_no: number;
    approved_text: string;
    approved_by?: string;
    notes?: string;
    mark_uncertain: boolean;
    type?: string;
    reading_order?: number;
    bbox?: [number, number, number, number] | null;
    reviewed_html?: string;
    table?: ReviewedTable | null;
    chunk_type?: string | null;
  },
): Promise<{ status: string }> {
  return jsonRequest(`/api/documents/${documentId}/blocks/${blockId}`, {
    method: 'PATCH',
    body: JSON.stringify(payload),
  });
}

export function reprocessBlock(
  documentId: string,
  blockId: string,
  payload: { page_no: number; mode: 'ai_correction' },
): Promise<ReprocessResponse> {
  return jsonRequest<ReprocessResponse>(`/api/documents/${documentId}/blocks/${blockId}/reprocess`, {
    method: 'POST',
    body: JSON.stringify(payload),
  });
}

export function patchBlockLayout(
  documentId: string,
  blockId: string,
  payload: LayoutPatch,
): Promise<{ status: string }> {
  return jsonRequest(`/api/documents/${documentId}/blocks/${blockId}/layout`, {
    method: 'PATCH',
    body: JSON.stringify(payload),
  });
}

export function patchBlockSize(
  documentId: string,
  blockId: string,
  payload: {
    page_no: number;
    display_width_px: number | null;
    display_height_px: number | null;
  },
): Promise<{ status: string }> {
  return jsonRequest(`/api/documents/${documentId}/blocks/${blockId}/size`, {
    method: 'PATCH',
    body: JSON.stringify(payload),
  });
}

export function exportDocument(documentId: string): Promise<ExportResponse> {
  return jsonRequest<ExportResponse>(`/api/documents/${documentId}/export`, {
    method: 'POST',
    body: JSON.stringify({}),
  });
}

export async function confirmEsign(documentId: string): Promise<void> {
  await exportDocument(documentId);
  await updateWorkflowProgress(documentId, 6);
}

async function downloadBinaryExport(
  documentId: string,
  path: string,
  accept: string,
  fallbackName: string,
): Promise<void> {
  const response = await fetch(path, {
    method: 'POST',
    credentials: 'include',
    headers: { Accept: accept, ...(await csrfHeaders('POST')) },
  });

  if (!response.ok) {
    if (response.status === 401) {
      await unauthorizedHandler?.();
      throw new Error('เข้าสู่ระบบแล้ว กรุณากดดาวน์โหลดอีกครั้ง');
    }
    if (response.status === 403) {
      const { alertError } = await import('../components/master/masterDialogs');
      await alertError('คุณไม่มีสิทธิ์ดำเนินการนี้กับเอกสารในหน่วยงานที่เลือก');
    }
    const data = (await response.json().catch(() => ({}))) as ApiErrorPayload;
    throw new Error(data.message ?? `Export failed (${response.status})`);
  }

  const blob = await response.blob();
  const url = URL.createObjectURL(blob);
  const anchor = document.createElement('a');
  anchor.href = url;

  const disposition = response.headers.get('Content-Disposition') ?? '';
  const starMatch = /filename\*=utf-8''([^;\n]+)/i.exec(disposition);
  if (starMatch) {
    anchor.download = decodeURIComponent(starMatch[1]);
  } else {
    const match = /filename="?([^";\n]+)"?/.exec(disposition);
    anchor.download = match?.[1] ?? fallbackName;
  }

  document.body.appendChild(anchor);
  anchor.click();
  document.body.removeChild(anchor);
  URL.revokeObjectURL(url);
}

export async function downloadPdfExport(documentId: string, fallbackName = `document-${documentId}.pdf`): Promise<void> {
  return downloadBinaryExport(
    documentId,
    `/api/documents/${documentId}/export-pdf`,
    'application/pdf',
    fallbackName,
  );
}

/**
 * Download the correct PDF for a published/public law row.
 *  - old doc             -> original uploaded file
 *  - new doc (published) -> the signed e-Sign PDF from MinIO (never the regenerated one)
 * Public rows are only ever visible after publish, so a new doc here is always signed.
 */
export function downloadPublishedPdf(
  documentId: string,
  documentType: string,
  fallbackName: string,
): void {
  if (documentType === 'old') {
    const anchor = document.createElement('a');
    anchor.href = documentFileDownloadUrl(documentId);
    anchor.download = fallbackName;
    document.body.appendChild(anchor);
    anchor.click();
    document.body.removeChild(anchor);
    return;
  }

  // New doc: redirect to the signed MinIO PDF (opens/downloads the signed file).
  window.open(signedEsignPdfUrl(documentId, true), '_blank', 'noopener');
}

export function reviewPdfPreviewUrl(documentId: string): string {
  return documentReadUrl(`/api/documents/${encodeURIComponent(documentId)}/export-pdf/preview`);
}

export function signedEsignPdfUrl(documentId: string, download = false): string {
  const path = documentReadUrl(`/api/documents/${encodeURIComponent(documentId)}/esign/signed-pdf`);
  return download ? `${path}?download=1` : `${path}?redirect=1`;
}

/** Same-origin PDF bytes: signed file when status is Y, otherwise the uploaded MinIO file. */
export function esignPreviewPdfUrl(documentId: string, download = false): string {
  const path = `/api/documents/${encodeURIComponent(documentId)}/esign/preview-pdf`;
  return download ? `${path}?download=1` : path;
}

export type SignedEsignPdfLinks = {
  status: string;
  filename: string;
  view: string;
  download: string;
};

export function fetchSignedEsignPdfLinks(documentId: string): Promise<SignedEsignPdfLinks> {
  return jsonRequest<SignedEsignPdfLinks>(`/api/documents/${encodeURIComponent(documentId)}/esign/signed-pdf`);
}

export async function downloadOriginalPdfExport(documentId: string): Promise<void> {
  return downloadBinaryExport(
    documentId,
    `/api/documents/${documentId}/export-pdf-original`,
    'application/pdf',
    `document-${documentId}.pdf`,
  );
}

export async function downloadWordExport(documentId: string): Promise<void> {
  return downloadBinaryExport(
    documentId,
    `/api/documents/${documentId}/export-word`,
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    `document-${documentId}.docx`,
  );
}

export type ESignSendSignerPayload = {
  citizen_id?: string;
  psn_citizenid?: string;
  docs_comment?: string;
  note?: string;
  name?: string;
};

export type ESignSendPayload = {
  signers: ESignSendSignerPayload[];
  owner_citizen_id?: string;
  comment?: string;
  return_type?: 'L' | 'A';
  attachments?: {
    attachment_name?: string;
    name?: string;
    attachment_filename?: string;
    filename?: string;
    attachment_bucket?: string;
    bucket?: string;
  }[];
};

export type ESignUploadResponse = {
  status: 'uploaded';
  document_id: string;
  minio_filename: string;
  bucket: string;
  return_url: string;
  doc_name: string;
  owner_citizen_id: string;
};

export type ESignSendResponse = {
  status: 'submitted';
  document_id: string;
  minio_filename: string;
  bucket: string;
  return_url: string;
  doc_name: string;
  owner_citizen_id: string;
  esign: Record<string, unknown>;
};

export type ESignCancelResponse = {
  status: 'cancelled';
  document_id: string;
  minio_filename: string;
  esign: Record<string, unknown>;
};

export function uploadDocumentESign(documentId: string, payload: ESignSendPayload): Promise<ESignUploadResponse> {
  return jsonRequest<ESignUploadResponse>(`/api/documents/${encodeURIComponent(documentId)}/esign/upload`, {
    method: 'POST',
    body: JSON.stringify(payload),
  });
}

export function submitDocumentESign(documentId: string, payload: ESignSendPayload): Promise<ESignSendResponse> {
  return jsonRequest<ESignSendResponse>(`/api/documents/${encodeURIComponent(documentId)}/esign/send`, {
    method: 'POST',
    body: JSON.stringify(payload),
  });
}

/** Upload PDF to MinIO first, then SendDocumentSign. MinIO success is kept even if send times out. */
export async function sendDocumentESign(
  documentId: string,
  payload: ESignSendPayload,
): Promise<ESignSendResponse> {
  await uploadDocumentESign(documentId, payload);

  try {
    return await submitDocumentESign(documentId, payload);
  } catch (error) {
    const reason = error instanceof Error ? error.message : 'ส่ง e-sign ไม่สำเร็จ';
    throw new Error(reason);
  }
}

export function cancelDocumentESign(
  documentId: string,
  payload: { psn_id?: string } = {},
): Promise<ESignCancelResponse> {
  return jsonRequest<ESignCancelResponse>(`/api/documents/${encodeURIComponent(documentId)}/esign/cancel`, {
    method: 'POST',
    body: JSON.stringify(payload),
  });
}

export function fetchLawFacets(): Promise<LawSearchFacets> {
  return jsonRequest<LawSearchFacets>('/api/laws/facets');
}

export function searchLaws(params: LawSearchParams, signal?: AbortSignal): Promise<LawSearchResponse> {
  return jsonRequest<LawSearchResponse>('/api/laws/search', {
    method: 'POST',
    body: JSON.stringify(params),
    signal,
  });
}

export function suggestLaws(params: LawSuggestParams, signal?: AbortSignal): Promise<LawSuggestResponse> {
  return jsonRequest<LawSuggestResponse>('/api/laws/suggest', {
    method: 'POST',
    body: JSON.stringify(params),
    signal,
  });
}

export function reprocessPageWithGemini(
  documentId: string,
  pageNo: number,
  scanExtractionMode: ScanExtractionMode = 'gemini',
): Promise<{ document_id: string; page_no: number; status: string }> {
  return jsonRequest(`/api/documents/${documentId}/pages/${pageNo}/reprocess`, {
    method: 'POST',
    body: JSON.stringify({ page_no: pageNo, scan_extraction_mode: scanExtractionMode }),
  });
}

export function reorderBlocks(
  documentId: string,
  blockIds: string[],
): Promise<{ document_id: string; status: string; reordered_block_ids: string[] }> {
  return jsonRequest(`/api/documents/${documentId}/blocks/reorder`, {
    method: 'POST',
    body: JSON.stringify({ block_ids: blockIds }),
  });
}

export function deleteBlock(
  documentId: string,
  blockId: string,
  pageNo: number,
): Promise<{ status: string }> {
  return jsonRequest(`/api/documents/${documentId}/blocks/${blockId}?page_no=${pageNo}`, {
    method: 'DELETE',
  });
}

export function mergeBlocks(
  documentId: string,
  blockIds: string[],
): Promise<{ status: string; block: DocumentBlock }> {
  return jsonRequest(`/api/documents/${documentId}/blocks/merge`, {
    method: 'POST',
    body: JSON.stringify({ block_ids: blockIds }),
  });
}

export function restoreBlocks(
  documentId: string,
  pages: Array<{ page_no: number; blocks: DocumentBlock[] }>,
): Promise<{ document_id: string; status: string }> {
  return jsonRequest(`/api/documents/${documentId}/blocks/restore`, {
    method: 'POST',
    body: JSON.stringify({ pages }),
  });
}

export function splitBlock(
  documentId: string,
  blockId: string,
  payload: {
    page_no: number;
    before_text: string;
    before_html: string;
    after_text: string;
    after_html: string;
  },
): Promise<{
  status: string;
  first: DocumentBlock;
  second: DocumentBlock;
}> {
  return jsonRequest(`/api/documents/${documentId}/blocks/${blockId}/split`, {
    method: 'POST',
    body: JSON.stringify(payload),
  });
}

export function createBlock(
  documentId: string,
  payload: {
    page_no: number;
    after_block_id?: string | null;
    type?: string;
    approved_text?: string;
    reviewed_html?: string;
  },
): Promise<{ status: string; block: DocumentBlock }> {
  return jsonRequest(`/api/documents/${documentId}/blocks`, {
    method: 'POST',
    body: JSON.stringify(payload),
  });
}

export function listDocuments(): Promise<{ documents: DocumentListItem[] }> {
  return jsonRequest('/api/documents');
}

export function deleteDocument(documentId: string): Promise<{ document_id: string; status: string }> {
  return jsonRequest<{ document_id: string; status: string }>(`/api/documents/${documentId}`, {
    method: 'DELETE',
  });
}

export function fetchReportSummary(filters: ReportFilters = {}): Promise<ReportSummary> {
  const params = new URLSearchParams();
  if (filters.date_from) params.set('date_from', filters.date_from);
  if (filters.date_to) params.set('date_to', filters.date_to);
  if (filters.type) params.set('type', filters.type);
  if (filters.status) params.set('status', filters.status);
  for (const g of filters.group ?? []) params.append('group[]', g);
  for (const a of filters.agency ?? []) params.append('agency[]', a);

  const qs = params.toString();
  return jsonRequest<ReportSummary>(`${!/^\/(admin|documents)(\/|$)/.test(window.location.pathname) ? '/api/public' : '/api'}/reports/summary${qs ? `?${qs}` : ''}`);
}

export function fetchPermissionDirectory(): Promise<PermissionDirectoryResponse> {
  return jsonRequest<PermissionDirectoryResponse>('/api/permission-directory');
}

export function listPermissionGroups(): Promise<{ groups: PermissionGroup[] }> {
  return jsonRequest<{ groups: PermissionGroup[] }>('/api/permission-groups');
}

export function fetchPermissionGroup(groupId: string): Promise<PermissionGroup> {
  return jsonRequest<PermissionGroup>(`/api/permission-groups/${groupId}`);
}

export function createPermissionGroup(payload: UpsertPermissionGroupPayload): Promise<PermissionGroup> {
  return jsonRequest<PermissionGroup>('/api/permission-groups', {
    method: 'POST',
    body: JSON.stringify(payload),
  });
}

export function updatePermissionGroup(groupId: string, payload: UpsertPermissionGroupPayload): Promise<PermissionGroup> {
  return jsonRequest<PermissionGroup>(`/api/permission-groups/${groupId}`, {
    method: 'PUT',
    body: JSON.stringify(payload),
  });
}

export function deletePermissionGroup(groupId: string): Promise<{ group_id: string; status: string }> {
  return jsonRequest<{ group_id: string; status: string }>(`/api/permission-groups/${groupId}`, {
    method: 'DELETE',
  });
}

export interface RagSkipResponse {
  document_id: string;
  rag_skipped: boolean;
}

export function updateRagSkipped(documentId: string, ragSkipped: boolean): Promise<RagSkipResponse> {
  return jsonRequest<RagSkipResponse>(`/api/documents/${encodeURIComponent(documentId)}/rag-skip`, {
    method: 'PATCH',
    body: JSON.stringify({ rag_skipped: ragSkipped }),
  });
}

export type AuditLogFilters = { action?: string; resource?: string[]; q?: string; unit?: string; actor?: string; document?: string; from?: string; to?: string; page?: number; per_page?: number };
export function auditLogQuery(params: AuditLogFilters): string {
  const query = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (Array.isArray(value)) value.forEach((item) => query.append(`${key}[]`, item));
    else if (value != null && value !== '') query.set(key, String(value));
  }
  return query.toString();
}
export function fetchAuditLogs(params: AuditLogFilters = {}): Promise<AuditLogResponse> {
  return jsonRequest<AuditLogResponse>(`/api/audit-logs?${auditLogQuery(params)}`);
}

export function fetchOversightSummary(): Promise<OversightSummary> {
  return jsonRequest<OversightSummary>('/api/oversight/summary');
}

export function fetchOversightMail(): Promise<OversightMailSettings> {
  return jsonRequest<OversightMailSettings>('/api/oversight/mail');
}

export function saveOversightMail(payload: OversightMailSavePayload): Promise<{
  templates: OversightMailSettings['templates'];
  reminder_days: number[];
}> {
  return jsonRequest<{
    templates: OversightMailSettings['templates'];
    reminder_days: number[];
  }>('/api/oversight/mail', {
    method: 'PUT',
    body: JSON.stringify(payload),
  });
}

export function sendOversightMail(documentId?: string): Promise<OversightMailSendResult> {
  return jsonRequest<OversightMailSendResult>('/api/oversight/mail/send', {
    method: 'POST',
    body: JSON.stringify(documentId ? { document_id: documentId } : {}),
  });
}

export function fetchOversightMailHistory(): Promise<{ items: OversightMailHistoryItem[] }> {
  return jsonRequest<{ items: OversightMailHistoryItem[] }>('/api/oversight/mail/history');
}

export async function fetchOversightNotice(documentId: string, query: string): Promise<OversightNotice> {
  const suffix = query.startsWith('?') ? query : query ? `?${query}` : '';
  const response = await fetch(`/api/oversight/notice/${encodeURIComponent(documentId)}${suffix}`, {
    headers: { Accept: 'application/json' },
  });
  if (response.status === 403) {
    throw new Error('ลิงก์นี้ใช้ไม่ได้หรือหมดอายุแล้ว');
  }
  if (response.status === 404) {
    throw new Error('ไม่พบรายละเอียดกำหนดของกฎหมายนี้');
  }
  if (!response.ok) {
    throw new Error('เปิดรายละเอียดไม่สำเร็จ');
  }
  return await response.json() as OversightNotice;
}

export function saveOversight(documentId: string, payload: OversightUpdatePayload): Promise<OversightItem> {
  return jsonRequest<OversightItem>(`/api/oversight/${encodeURIComponent(documentId)}`, {
    method: 'PUT',
    body: JSON.stringify(payload),
  });
}
