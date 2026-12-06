import { createRouter, createWebHistory } from 'vue-router';
import Home from '@/views/Home.vue';
import Catalog from '@/views/Catalog.vue';
import ServiceCatalog from '@/views/ServiceCatalog.vue';
import ProductDetail from '@/views/ProductDetail.vue';
import Cart from '@/views/Cart.vue';
import Checkout from '@/views/Checkout.vue';
import Login from '@/views/Login.vue';
import Register from '@/views/Register.vue';
import EmailVerification from '@/views/EmailVerification.vue';
import Profile from '@/views/Profile.vue';
const Orders = () => import('./views/Orders.vue');
const OrderSuccess = () => import('./views/OrderSuccess.vue');
const PaymentReturn = () => import('./views/PaymentReturn.vue');
const OrderTracking = () => import('./views/OrderTracking.vue');
import About from '@/views/About.vue';
import Contact from '@/views/Contact.vue';
const NewsIndex = () => import('@/views/NewsIndex.vue');
const NewsDetail = () => import('@/views/NewsDetail.vue');
const AdminDashboard = () => import('./views/admin/Dashboard.vue');
import AdminProducts from '@/views/admin/Products.vue';
// import AdminOrders from '@/views/admin/Orders.vue'; // Need to create or reuse
import AdminSliders from '@/views/admin/Sliders.vue';

const routes = [
    { path: '/', component: Home },
    { path: '/catalog', name: 'Catalog', component: Catalog },
    { path: '/services', name: 'ServiceCatalog', component: ServiceCatalog },
    { path: '/product/:slug', name: 'ProductDetail', component: ProductDetail },
    { path: '/cart', component: Cart, meta: { noindex: true } },
    { path: '/checkout', component: Checkout, meta: { noindex: true } },
    { path: '/login', component: Login, meta: { noindex: true } },
    { path: '/register', component: Register, meta: { noindex: true } },
    { path: '/verificar-correo', name: 'EmailVerification', component: EmailVerification, meta: { noindex: true } },
    { path: '/email/verify/:id/:hash', name: 'EmailVerificationLink', component: EmailVerification, meta: { noindex: true } },
    {
        path: '/email/verification',
        meta: { noindex: true },
        redirect: (to) => {
            const result = to.query.result;

            return {
                name: 'EmailVerification',
                query: {
                    status: result === 'verified' ? 'verified' : result === 'invalid' ? 'invalid' : 'pending',
                },
            };
        },
    },
    { path: '/profile', component: Profile, meta: { requiresAuth: true, noindex: true } },
    { path: '/treasury/payments', name: 'treasury-payments', component: () => import('@/views/treasury/TreasuryPayments.vue'), meta: { requiresTreasury: true, noindex: true } },
    { path: '/admin/billing', name: 'billing-inbox', component: () => import('@/views/admin/BillingInbox.vue'), meta: { requiresBilling: true, noindex: true } },
    { path: '/orders', name: 'Orders', component: Orders, meta: { requiresAuth: true, noindex: true } },
    { path: '/orders/payment-return', name: 'PaymentReturn', component: PaymentReturn, meta: { requiresAuth: true, noindex: true } },
    { path: '/orders/success/:id', name: 'OrderSuccess', component: OrderSuccess, meta: { requiresAuth: true, noindex: true } },
    { path: '/orders/:id/tracking', name: 'OrderTracking', component: OrderTracking, meta: { requiresAuth: true, noindex: true } },
    { path: '/about', name: 'About', component: About },
    { path: '/contact', component: Contact },
    { path: '/guias', name: 'GuideIndex', component: NewsIndex },
    { path: '/guias/:slug', name: 'GuideDetail', component: NewsDetail },

    // Admin Routes
    { path: '/admin/dashboard', component: AdminDashboard, meta: { requiresAdmin: true } },
    { path: '/admin/users', component: () => import('@/views/admin/Users.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/auditoria', component: () => import('@/views/admin/AuditLogs.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/contact-inquiries', component: () => import('@/views/admin/ContactInquiries.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/reports/management', name: 'admin-management-reports', component: () => import('@/views/admin/ManagementReports.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/products', component: AdminProducts, meta: { requiresAdmin: true } },
    { path: '/admin/product-promotions', name: 'admin-product-promotions', component: () => import('@/views/admin/ProductPromotions.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/product-reviews', name: 'admin-product-reviews', component: () => import('@/views/admin/ProductReviews.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/branches', component: () => import('@/views/admin/Branches.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/locations', component: () => import('@/views/admin/Territories.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/warehouses', component: () => import('@/views/admin/Warehouses.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/shipping', component: () => import('@/views/admin/ShippingZones.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/inventory', component: () => import('@/views/admin/Inventory.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/categories', component: () => import('@/views/admin/Categories.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/services', name: 'admin-services', component: () => import('@/views/admin/Services.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/brands', component: () => import('@/views/admin/Brands.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/news', component: () => import('@/views/admin/News.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/sliders', component: AdminSliders, meta: { requiresAdmin: true } },
    { path: '/admin/orders', component: () => import('@/views/admin/Orders.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/service-work-orders', name: 'service-work-orders', component: () => import('@/views/admin/ServiceWorkOrders.vue'), meta: { requiresServiceWorkOrders: true } },
    { path: '/admin/delivery-drivers', component: () => import('@/views/admin/DeliveryDrivers.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/delivery-vehicles', component: () => import('@/views/admin/DeliveryVehicles.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/payment-settings', component: () => import('@/views/admin/PaymentSettings.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/business-profile', name: 'admin-business-profile', component: () => import('@/views/admin/BusinessProfile.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/electronic-invoicing', name: 'admin-electronic-invoicing', component: () => import('@/views/admin/ElectronicInvoicingSettings.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/treasury/receiving-accounts', name: 'admin-treasury-receiving-accounts', component: () => import('@/views/admin/TreasuryReceivingAccounts.vue'), meta: { requiresAdmin: true } },
    { path: '/admin/pos/registers', name: 'admin-pos-registers', component: () => import('@/views/admin/PosRegisters.vue'), meta: { requiresAdmin: true } },
    { path: '/pos', name: 'pos-sales', component: () => import('@/views/PosSales.vue'), meta: { requiresPos: true, noindex: true } },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
    scrollBehavior(to, from, savedPosition) {
        if (savedPosition) return new Promise(resolve => setTimeout(() => resolve(savedPosition), 150));
        if (to.name === 'Catalog' && from.name === 'ProductDetail') {
            const stored = sessionStorage.getItem(`catalog:scroll:${to.fullPath}`);
            if (stored) return new Promise(resolve => setTimeout(() => resolve({ top: Number(stored) }), 200));
        }
        if (to.name === 'Catalog' && from.name === 'Catalog' && to.query.page !== from.query.page) {
            return new Promise(resolve => setTimeout(() => resolve({ el: '#catalog-results', top: 100 }), 150));
        }
        return { top: 0 };
    },
});

import { useAuthStore } from './stores/auth';

router.beforeEach(async (to, from, next) => {
    const authStore = useAuthStore();

    // Check if user is logged in, if not try to fetch user if token exists
    const isEmailVerificationRoute = ['EmailVerification', 'EmailVerificationLink'].includes(to.name);
    if (!isEmailVerificationRoute && !authStore.user && authStore.token) {
        await authStore.fetchUser();
    }

    if (to.meta.requiresAuth && !authStore.isAuthenticated) {
        next({ path: '/login', query: { redirect: to.fullPath } });
    } else if (to.meta.requiresServiceWorkOrders) {
        if (!authStore.isAuthenticated) next({ path: '/login', query: { redirect: to.fullPath } });
        else if (!authStore.isAdmin && authStore.user?.role !== 'service_technician') next('/');
        else next();
    } else if (to.meta.requiresAdmin) {
        if (!authStore.isAuthenticated) {
            next({ path: '/login', query: { redirect: to.fullPath } });
        } else if (!authStore.isAdmin) {
            next('/');
        } else {
            next();
        }
    } else if (to.meta.requiresTreasury) {
        if (!authStore.isAuthenticated) {
            next({ path: '/login', query: { redirect: to.fullPath } });
        } else if (!authStore.isTreasury) {
            next('/');
        } else {
            next();
        }
    } else if (to.meta.requiresBilling) {
        if (!authStore.isAuthenticated) {
            next({ path: '/login', query: { redirect: to.fullPath } });
        } else if (!authStore.isAdmin && !authStore.isBilling) {
            next('/');
        } else {
            next();
        }
    } else if (to.meta.requiresPos) {
        if (!authStore.isAuthenticated) next({ path: '/login', query: { redirect: to.fullPath } });
        else if (!authStore.user?.can_access_pos) next('/');
        else next();
    } else {
        next();
    }
});

export default router;
