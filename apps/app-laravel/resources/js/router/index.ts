import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router';
import { useAuthStore } from '../stores/authStore';

// Use dynamic imports (route-level code splitting)
const PublicHomePage = () => import('../pages/public/PublicHomePage.vue');
const LawDatabasePage = () => import('../pages/public/LawDatabasePage.vue');
const LoginPage = () => import('../pages/auth/LoginPage.vue');
const OversightNoticePage = () => import('../pages/public/OversightNoticePage.vue');
const AdminDashboardPage = () => import('../pages/admin/AdminDashboardPage.vue');
const AdminLawListPage = () => import('../pages/admin/AdminLawListPage.vue');
const AdminUploadPage = () => import('../pages/admin/AdminUploadPage.vue');
const AdminReportPage = () => import('../pages/admin/AdminReportPage.vue');
const AdminExecutiveDashboardPage = () => import('../pages/admin/AdminExecutiveDashboardPage.vue');
const AdminOversightPage = () => import('../pages/admin/AdminOversightPage.vue');
const AdminOversightMailPage = () => import('../pages/admin/AdminOversightMailPage.vue');
const AdminCommentsPage = () => import('../pages/admin/AdminCommentsPage.vue');
const AdminCommentDetailPage = () => import('../pages/admin/AdminCommentDetailPage.vue');
const AdminAuditLogPage = () => import('../pages/admin/AdminAuditLogPage.vue');
const AdminOcrQueuePage = () => import('../pages/admin/AdminOcrQueuePage.vue');
const AdminRelationsHubPage = () => import('../pages/admin/AdminRelationsHubPage.vue');
const AdminShowRelationsPage = () => import('../pages/admin/AdminShowRelationsPage.vue');
const EnforcementStatusPage = () => import('../pages/admin/master/EnforcementStatusPage.vue');
const LawTypePage = () => import('../pages/admin/master/LawTypePage.vue');
const LawCategoryPage = () => import('../pages/admin/master/LawCategoryPage.vue');
const LegalStructurePage = () => import('../pages/admin/master/LegalStructurePage.vue');
const ChangeStatusPage = () => import('../pages/admin/master/ChangeStatusPage.vue');
const UploadPage = () => import('../pages/UploadPage.vue');
const ReviewPage = () => import('../pages/review/ReviewPage.vue');
const ComposePage = () => import('../pages/compose/ComposePage.vue');
const PreviewPage = () => import('../pages/preview/PreviewPage.vue');
const RagPage = () => import('../pages/rag/RagPage.vue');
const ResultPage = () => import('../pages/result/ResultPage.vue');
const LawInfoPage = () => import('../pages/law-info/LawInfoPage.vue');
const LawRelationsPage = () => import('../pages/law-relations/LawRelationsPage.vue');
const PermissionAccessPage = () => import('../pages/permissions/PermissionAccessPage.vue');
const EditPage = () => import('../pages/edit/EditPage.vue');
const ESignPage = () => import('../pages/esign/ESignPage.vue');
const ESignPreviewPage = () => import('../pages/esign/ESignPreviewPage.vue');
const ESignStatusPage = () => import('../pages/esign/ESignStatusPage.vue');
const LawPage = () => import('../pages/law/LawPage.vue');
const LawCommentsPage = () => import('../pages/law/LawCommentsPage.vue');
const LawVersionsPage = () => import('../pages/law/LawVersionsPage.vue');
const PublicShowRelationsPage = () => import('../pages/public/PublicShowRelationsPage.vue');
const MinioTestPage = () => import('../pages/dev/MinioTestPage.vue');

const UsersPage = () => import('../pages/admin/UsersPage.vue');

const routes: RouteRecordRaw[] = [
  { path: '/', name: 'home', component: PublicHomePage, meta: { bareLayout: true } },
  { path: '/select-unit', redirect: '/admin' },
  { path: '/login', name: 'login', component: LoginPage, meta: { bareLayout: true } },
  { path: '/database', name: 'law-database', component: LawDatabasePage, meta: { bareLayout: true } },
  { path: '/admin/users', name: 'admin-users', component: UsersPage, meta: { bareLayout: true } },
  { path: '/admin/users/:username', name: 'admin-user', component: UsersPage, meta: { bareLayout: true } },
  { path: '/admin/units/:code', name: 'admin-unit-members', component: () => import('../pages/admin/UnitMembersPage.vue'), meta: { bareLayout: true } },
  { path: '/admin/units', name: 'admin-units', component: () => import('../pages/admin/UnitsPage.vue'), meta: { bareLayout: true } },
  { path: '/admin', name: 'admin', component: AdminDashboardPage, meta: { bareLayout: true } },
  { path: '/dashboard', name: 'dashboard', component: AdminExecutiveDashboardPage, meta: { bareLayout: true } },
  { path: '/admin/executive-dashboard', redirect: '/dashboard' },
  { path: '/admin/laws', name: 'admin-laws', component: AdminLawListPage, meta: { bareLayout: true } },
  { path: '/admin/reports', name: 'admin-reports', component: AdminReportPage, meta: { bareLayout: true } },
  { path: '/admin/oversight', name: 'admin-oversight', component: AdminOversightPage, meta: { bareLayout: true } },
  { path: '/admin/oversight-mail', name: 'admin-oversight-mail', component: AdminOversightMailPage, meta: { bareLayout: true } },
  { path: '/admin/comments', name: 'admin-comments', component: AdminCommentsPage, meta: { bareLayout: true } },
  { path: '/admin/comments/:commentId', name: 'admin-comment-detail', component: AdminCommentDetailPage, props: true, meta: { bareLayout: true } },
  { path: '/admin/audit-logs', name: 'admin-audit-logs', component: AdminAuditLogPage, meta: { bareLayout: true } },
  { path: '/admin/upload', name: 'admin-upload', component: AdminUploadPage, meta: { bareLayout: true } },
  { path: '/admin/ocr-queue', name: 'admin-ocr-queue', component: AdminOcrQueuePage, meta: { bareLayout: true } },
  { path: '/admin/relations', name: 'admin-relations', component: AdminRelationsHubPage, meta: { bareLayout: true } },
  { path: '/admin/show-relations/:documentId?', name: 'admin-show-relations', component: AdminShowRelationsPage, props: true, meta: { bareLayout: true } },
  { path: '/admin/master/law-types', name: 'admin-master-law-types', component: LawTypePage, meta: { bareLayout: true } },
  { path: '/admin/master/categories', name: 'admin-master-categories', component: LawCategoryPage, meta: { bareLayout: true } },
  { path: '/admin/master/legal-structures', name: 'admin-master-legal-structures', component: LegalStructurePage, meta: { bareLayout: true } },
  { path: '/admin/master/change-status', name: 'admin-master-change-status', component: ChangeStatusPage, meta: { bareLayout: true } },
  { path: '/admin/master/enforcement-status', name: 'admin-master-enforcement-status', component: EnforcementStatusPage, meta: { bareLayout: true } },
  { path: '/upload', name: 'upload-legacy', component: UploadPage },
  { path: '/documents/:documentId/review', name: 'review', component: ReviewPage, props: true, meta: { bareLayout: true } },
  { path: '/documents/:documentId/edit', name: 'edit', component: EditPage, props: true, meta: { bareLayout: true } },
  { path: '/documents/:documentId/compose', name: 'compose', component: ComposePage, props: true, meta: { bareLayout: true } },
  { path: '/documents/:documentId/law-info', name: 'law-info', component: LawInfoPage, props: true, meta: { bareLayout: true } },
  { path: '/documents/:documentId/relations', name: 'law-relations', component: LawRelationsPage, props: true, meta: { bareLayout: true } },
  { path: '/documents/:documentId/permissions', name: 'document-permissions', component: PermissionAccessPage, props: true, meta: { bareLayout: true } },
  { path: '/documents/:documentId/esign', name: 'esign', component: ESignPage, props: true, meta: { bareLayout: true } },
  { path: '/documents/:documentId/esign/preview', name: 'esign-preview', component: ESignPreviewPage, props: true, meta: { bareLayout: true } },
  { path: '/documents/:documentId/esign/status', name: 'esign-status', component: ESignStatusPage, props: true, meta: { bareLayout: true } },
  { path: '/documents/:documentId/rag', name: 'rag', component: RagPage, props: true, meta: { bareLayout: true } },
  { path: '/documents/:documentId/result', name: 'result', component: ResultPage, props: true, meta: { bareLayout: true } },
  { path: '/documents/:documentId/preview', name: 'preview', component: PreviewPage, props: true, meta: { bareLayout: true } },
  { path: '/law/:documentId/versions', name: 'law-versions', component: LawVersionsPage, props: true, meta: { bareLayout: true } },
  { path: '/law/relations/:documentId?', name: 'public-show-relations', component: PublicShowRelationsPage, props: true, meta: { bareLayout: true } },
  { path: '/law/:documentId/comments', name: 'law-comments', component: LawCommentsPage, props: true, meta: { bareLayout: true } },
  { path: '/law/:documentId', name: 'law', component: LawPage, props: true, meta: { bareLayout: true } },
  { path: '/oversight/notice/:documentId', name: 'oversight-notice', component: OversightNoticePage, props: true, meta: { bareLayout: true } },
  // Dev-only MinIO test page   excluded from production builds.
  ...(import.meta.env.DEV
    ? [{ path: '/dev/minio', name: 'dev-minio', component: MinioTestPage, meta: { bareLayout: false } } as RouteRecordRaw]
    : []),
];

export const router = createRouter({
  history: createWebHistory(),
  routes,
  scrollBehavior(to, from, savedPosition) {
    if (savedPosition) {
      return savedPosition;
    }
    return { top: 0 };
  },
});

router.beforeEach(async (to) => {
  const auth = useAuthStore();
  await auth.fetchMe(auth.isAuthenticated);


  if ((to.path === '/admin/units' || to.path.startsWith('/admin/units/')) && !auth.canManageUnits) {
    return !auth.isAuthenticated
      ? { path: '/login', query: { redirect: to.fullPath } }
      : { path: auth.isAdminRole ? '/admin' : '/' };
  }

  if (to.path === '/admin/users' || to.path.startsWith('/admin/users/')) {
    if (!auth.isAuthenticated) return { path: '/login', query: { redirect: to.fullPath } };
    if (!auth.canManageUnits) return { path: auth.isAdminRole ? '/admin' : '/' };
  }

  if (to.path === '/admin/audit-logs') {
    if (!auth.isAuthenticated) return { path: '/login', query: { redirect: to.fullPath } };
    return auth.canViewAudit ? true : { path: auth.isAdminRole ? '/admin' : '/' };
  }

  if (to.path === '/dashboard') {
    if (!auth.isAuthenticated) return { path: '/login', query: { redirect: to.fullPath } };
    return auth.canViewExecutive ? true : { path: auth.isAdminRole ? '/admin' : '/' };
  }

  if (auth.acting_mode === 'user' && (to.path.startsWith('/admin') || to.path.startsWith('/documents'))) return { path: '/' };

  if (!auth.authEnforced) return true;

  const guarded = to.path.startsWith('/admin') || to.path.startsWith('/documents');
  if (guarded && !auth.isAuthenticated) {
    return { path: '/login', query: { redirect: to.fullPath } };
  }
  if (to.path.startsWith('/admin') && !auth.isAdminRole && !((to.path === '/admin/units' || to.path.startsWith('/admin/units/')) && auth.canManageUnits)) {
    return { path: '/' };
  }

  return true;
});
