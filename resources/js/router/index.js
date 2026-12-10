import { createRouter, createWebHistory } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import { featureForPath } from '@/config/features';
import { pagePermissionFor } from '@/config/pagePermissions';
import { triggerFadeUp } from '@/utils/fadeUp';

const routes = [
    {
        path: '/',
        component: () => import('@/layouts/PublicLayout.vue'),
        children: [
            { path: '', name: 'home', component: () => import('@/views/public/Home.vue') },
            { path: 'about', name: 'about', component: () => import('@/views/public/About.vue') },
            { path: 'vision', name: 'vision', component: () => import('@/views/public/Vision.vue') },
            { path: 'contact', name: 'contact', component: () => import('@/views/public/Contact.vue') },
            { path: 'inquiry', name: 'inquiry', component: () => import('@/views/public/Inquiry.vue') },
            { path: 'purchase-request', name: 'purchase-request', component: () => import('@/views/public/PurchaseRequest.vue') },
            { path: 'categories', name: 'categories', component: () => import('@/views/public/Categories.vue') },
            { path: 'products', name: 'products', component: () => import('@/views/public/Products.vue') },
            { path: 'category/:slug', name: 'category.detail', component: () => import('@/views/public/CategoryDetail.vue') },
            { path: 'product/:slug', name: 'product.detail', component: () => import('@/views/public/ProductDetail.vue') },
            { path: 'cart', name: 'cart', component: () => import('@/views/public/Cart.vue') },
            { path: 'customer-orders', name: 'customer.orders', component: () => import('@/views/public/CustomerOrders.vue') },
            { path: 'featured-products', name: 'featured.products', component: () => import('@/views/FeaturedProducts.vue') },
            { path: 'special-offers', name: 'special.offers', component: () => import('@/views/public/SpecialOffers.vue') },
            // Rendered inside the public layout so a 404 still has the navbar and
            // footer to navigate out of, instead of being a dead end.
            { path: ':pathMatch(.*)*', name: 'not-found', component: () => import('@/views/public/NotFound.vue') },
        ]
    },
    {
        path: '/admin/vue',
        redirect: '/admin/dashboard'
    },
    {
        path: '/login',
        name: 'login',
        component: () => import('@/views/Login.vue')
    },
    {
        path: '/admin',
        component: () => import('@/layouts/AdminLayout.vue'),
        meta: { requiresAuth: true },
        redirect: '/admin/dashboard',
        children: [
            {
                path: 'dashboard',
                name: 'admin.dashboard',
                component: () => import('@/views/admin/DashboardHome.vue')
            },
            {
                path: 'docs',
                name: 'admin.docs',
                component: () => import('@/views/admin/Documentation.vue')
            },
            {
                path: 'documentation',
                redirect: '/admin/docs'
            },
            {
                path: 'products',
                name: 'admin.products.index',
                component: () => import('@/views/admin/products/Index.vue')
            },
            {
                path: 'products/create',
                name: 'admin.products.create',
                component: () => import('@/views/admin/products/Form.vue')
            },
            {
                path: 'products/:id',
                name: 'admin.products.show',
                component: () => import('@/views/admin/products/Show.vue')
            },
            {
                path: 'products/:id/edit',
                name: 'admin.products.edit',
                component: () => import('@/views/admin/products/Form.vue')
            },
            {
                path: 'products/units',
                name: 'admin.products.units',
                component: () => import('@/views/admin/products/ProductUnits.vue')
            },
            {
                path: 'products/price-offer',
                name: 'admin.products.price-offer',
                component: () => import('@/views/admin/products/PriceOffer.vue')
            },
            {
                path: 'categories',
                name: 'admin.categories.index',
                component: () => import('@/views/admin/categories/Index.vue')
            },
            {
                path: 'categories/create',
                name: 'admin.categories.create',
                component: () => import('@/views/admin/categories/Form.vue')
            },
            {
                path: 'categories/:id/edit',
                name: 'admin.categories.edit',
                component: () => import('@/views/admin/categories/Form.vue')
            },
            {
                path: 'profile',
                name: 'admin.profile',
                component: () => import('@/views/admin/Profile.vue')
            },
            {
                path: 'settings',
                name: 'admin.settings',
                component: () => import('@/views/admin/Settings.vue'),
                meta: { settings: true }
            },
            {
                // Currencies and their rates. Separate from settings because a
                // rate is a dated record with history, not a value in a form.
                path: 'currencies',
                name: 'admin.currencies',
                component: () => import('@/views/admin/settings/Currencies.vue')
            },
            {
                path: 'special-offers',
                name: 'admin.special-offers',
                component: () => import('@/views/admin/SpecialOffers.vue')
            },
            {
                path: 'secondary-navbar',
                name: 'admin.secondary-navbar',
                component: () => import('@/views/admin/SecondaryNavbar.vue')
            },
            // Accounting
            {
                path: 'accounting',
                name: 'admin.accounting.index',
                component: () => import('@/views/admin/accounting/Index.vue')
            },
            {
                path: 'accounting/journal',
                name: 'admin.accounting.journal',
                component: () => import('@/views/admin/accounting/Journal.vue')
            },
            {
                path: 'accounting/chart-of-accounts',
                name: 'admin.accounting.chart-of-accounts',
                component: () => import('@/views/admin/accounting/ChartOfAccounts.vue')
            },
            {
                path: 'accounting/ledger',
                name: 'admin.accounting.ledger',
                component: () => import('@/views/admin/accounting/Ledger.vue')
            },
            {
                path: 'accounting/trial-balance',
                name: 'admin.accounting.trial-balance',
                component: () => import('@/views/admin/accounting/TrialBalance.vue')
            },
            {
                path: 'accounting/income-statement',
                name: 'admin.accounting.income-statement',
                component: () => import('@/views/admin/accounting/IncomeStatement.vue')
            },
            {
                path: 'accounting/balance-sheet',
                name: 'admin.accounting.balance-sheet',
                component: () => import('@/views/admin/accounting/BalanceSheet.vue')
            },
            {
                path: 'accounting/periods',
                name: 'admin.accounting.periods',
                component: () => import('@/views/admin/accounting/Periods.vue')
            },
            {
                path: 'accounting/aging',
                name: 'admin.accounting.aging',
                component: () => import('@/views/admin/accounting/Aging.vue')
            },
            {
                path: 'accounting/vat-return',
                name: 'admin.accounting.vat-return',
                component: () => import('@/views/admin/accounting/VatReturn.vue')
            },
            {
                path: 'accounting/cash-flow',
                name: 'admin.accounting.cash-flow',
                component: () => import('@/views/admin/accounting/CashFlow.vue')
            },
            {
                path: 'accounting/party-statement',
                name: 'admin.accounting.party-statement',
                component: () => import('@/views/admin/accounting/PartyStatement.vue'),
                // Also open to a sales rep, for their own clients only.
                meta: { customerStatements: true }
            },
            {
                path: 'accounting/fixed-assets',
                name: 'admin.accounting.fixed-assets',
                component: () => import('@/views/admin/accounting/FixedAssets.vue')
            },
            {
                path: 'accounting/bank-reconciliation',
                name: 'admin.accounting.bank-reconciliation',
                component: () => import('@/views/admin/accounting/BankReconciliation.vue')
            },
            {
                path: 'accounting/cost-centers',
                name: 'admin.accounting.cost-centers',
                component: () => import('@/views/admin/accounting/CostCenters.vue')
            },
            // Inventory
            {
                path: 'inventory',
                name: 'admin.inventory.index',
                component: () => import('@/views/admin/inventory/Index.vue')
            },
            {
                path: 'inventory/movements',
                name: 'admin.inventory.movements',
                component: () => import('@/views/admin/inventory/Movements.vue')
            },
            // Sales
            {
                path: 'sales',
                name: 'admin.sales.index',
                component: () => import('@/views/admin/sales/Index.vue')
            },
            {
                path: 'sales/field-visits',
                name: 'admin.sales.field-visits',
                component: () => import('@/views/admin/sales/FieldVisits.vue')
            },
            {
                path: 'sales/invoices',
                name: 'admin.sales.invoices',
                component: () => import('@/views/admin/sales/Invoices.vue')
            },
            {
                path: 'sales/invoices/create',
                name: 'admin.sales.invoices.create',
                component: () => import('@/views/admin/sales/InvoiceForm.vue')
            },
            {
                path: 'sales/invoices/:id/edit',
                name: 'admin.sales.invoices.edit',
                component: () => import('@/views/admin/sales/InvoiceForm.vue')
            },
            {
                path: 'sales/customers',
                name: 'admin.sales.customers',
                component: () => import('@/views/admin/sales/Customers.vue')
            },
            {
                path: 'sales/quotes',
                name: 'admin.quotes.index',
                component: () => import('@/views/admin/sales/Quotes.vue')
            },
            {
                path: 'sales/quotes/create',
                name: 'admin.quotes.create',
                component: () => import('@/views/admin/sales/Quotes.vue')
            },
            {
                path: 'sales/sales-orders',
                name: 'admin.sales-orders.index',
                component: () => import('@/views/admin/sales/SalesOrders.vue')
            },
            {
                path: 'sales/sales-orders/create',
                name: 'admin.sales-orders.create',
                component: () => import('@/views/admin/sales/SalesOrderForm.vue')
            },
            {
                path: 'sales/sales-orders/:id/edit',
                name: 'admin.sales-orders.edit',
                component: () => import('@/views/admin/sales/SalesOrderForm.vue')
            },
            {
                path: 'sales/payments',
                name: 'admin.payments.index',
                component: () => import('@/views/admin/sales/Payments.vue')
            },
            {
                path: 'sales/reports',
                name: 'admin.reports.professional-sales',
                component: () => import('@/views/admin/reports/ProfessionalSales.vue')
            },
            // Purchases
            {
                path: 'purchases',
                name: 'admin.purchases.index',
                component: () => import('@/views/admin/purchases/Index.vue')
            },
            {
                path: 'purchases/suppliers',
                name: 'admin.purchases.suppliers',
                component: () => import('@/views/admin/purchases/Suppliers.vue')
            },
            {
                path: 'purchases/orders',
                name: 'admin.purchases.orders',
                component: () => import('@/views/admin/purchases/Orders.vue')
            },
            {
                path: 'purchases/receipts',
                name: 'admin.purchase-receipts.index',
                component: () => import('@/views/admin/purchases/Receipts.vue')
            },
            {
                path: 'purchases/payments',
                name: 'admin.supplier-payments.index',
                component: () => import('@/views/admin/purchases/Payments.vue')
            },
            {
                path: 'purchases/returns',
                name: 'admin.purchase-returns.index',
                component: () => import('@/views/admin/purchases/Returns.vue')
            },
            {
                path: 'purchases/report',
                name: 'admin.purchases.report',
                component: () => import('@/views/admin/purchases/Report.vue')
            },
            // HR
            {
                path: 'hr',
                name: 'admin.hr.index',
                component: () => import('@/views/admin/hr/Index.vue')
            },
            {
                path: 'hr/employees',
                name: 'admin.hr.employees',
                component: () => import('@/views/admin/hr/Employees.vue')
            },
            {
                path: 'hr/employees/create',
                name: 'admin.hr.employees.create',
                component: () => import('@/views/admin/hr/EmployeeForm.vue')
            },
            {
                path: 'hr/employees/:id/edit',
                name: 'admin.hr.employees.edit',
                component: () => import('@/views/admin/hr/EmployeeForm.vue')
            },
            {
                path: 'hr/attendance',
                name: 'admin.hr.attendance',
                component: () => import('@/views/admin/hr/Attendance.vue')
            },
            {
                path: 'hr/employee-customers',
                name: 'admin.hr.employee-customers',
                component: () => import('@/views/admin/hr/EmployeeCustomers.vue')
            },
            {
                path: 'hr/attendance/create',
                name: 'admin.hr.attendance.create',
                component: () => import('@/views/admin/hr/AttendanceForm.vue')
            },
            {
                path: 'hr/attendance/:id/edit',
                name: 'admin.hr.attendance.edit',
                component: () => import('@/views/admin/hr/AttendanceForm.vue')
            },
            {
                path: 'hr/leaves',
                name: 'admin.hr.leaves',
                component: () => import('@/views/admin/hr/Leaves.vue')
            },
            {
                path: 'hr/leaves/create',
                name: 'admin.hr.leaves.create',
                component: () => import('@/views/admin/hr/LeaveRequestForm.vue')
            },
            {
                path: 'hr/leaves/:id/edit',
                name: 'admin.hr.leaves.edit',
                component: () => import('@/views/admin/hr/LeaveRequestForm.vue')
            },
            {
                path: 'hr/payrolls',
                name: 'admin.payrolls.index',
                component: () => import('@/views/admin/hr/Payrolls.vue')
            },
            {
                path: 'hr/commissions',
                name: 'admin.hr.commissions',
                component: () => import('@/views/admin/hr/CommissionStatement.vue')
            },
            // CRM
            {
                path: 'crm',
                name: 'admin.crm.index',
                component: () => import('@/views/admin/crm/Index.vue')
            },
            {
                path: 'crm/customers',
                name: 'admin.crm.customers',
                component: () => import('@/views/admin/crm/Customers.vue')
            },
            {
                path: 'crm/customers/create',
                name: 'admin.crm.customers.create',
                component: () => import('@/views/admin/crm/CustomerForm.vue'),
                meta: { permission: 'customers.create' }
            },
            {
                path: 'crm/customers/:id',
                name: 'admin.crm.customers.show',
                component: () => import('@/views/admin/crm/CustomerShow.vue')
            },
            {
                path: 'crm/customers/:id/edit',
                name: 'admin.crm.customers.edit',
                component: () => import('@/views/admin/crm/CustomerForm.vue')
            },
            {
                path: 'crm/tickets',
                name: 'admin.crm.tickets',
                component: () => import('@/views/admin/crm/Tickets.vue')
            },
            {
                path: 'crm/tickets/create',
                name: 'admin.crm.tickets.create',
                component: () => import('@/views/admin/crm/TicketForm.vue')
            },
            {
                path: 'crm/tickets/:id/edit',
                name: 'admin.crm.tickets.edit',
                component: () => import('@/views/admin/crm/TicketForm.vue')
            },
            // Reports
            {
                path: 'reports',
                name: 'admin.reports.index',
                component: () => import('@/views/admin/reports/Index.vue')
            },
            {
                path: 'reports/sales',
                name: 'admin.reports.sales',
                component: () => import('@/views/admin/reports/Sales.vue')
            },
            {
                path: 'reports/product-kpi',
                name: 'admin.reports.product-kpi',
                component: () => import('@/views/admin/reports/ProductKpi.vue')
            },
            {
                path: 'reports/inventory',
                name: 'admin.reports.inventory',
                component: () => import('@/views/admin/reports/Inventory.vue')
            },
            {
                path: 'reports/financial',
                name: 'admin.reports.financial',
                component: () => import('@/views/admin/reports/Financial.vue')
            },
            {
                path: 'reports/payroll',
                name: 'admin.reports.payroll',
                component: () => import('@/views/admin/reports/Payroll.vue')
            },
            // Production
            {
                path: 'production',
                name: 'admin.production.index',
                component: () => import('@/views/admin/production/Index.vue')
            },
            // POS
            {
                path: 'pos',
                name: 'admin.pos',
                component: () => import('@/views/admin/Pos.vue')
            },
            // Purchase Requests
            {
                path: 'purchase-requests',
                name: 'admin.purchase-requests.index',
                component: () => import('@/views/admin/purchaseRequests/Index.vue')
            },
            {
                path: 'purchase-requests/:id',
                name: 'admin.purchase-requests.show',
                component: () => import('@/views/admin/purchaseRequests/Show.vue')
            },
            // Inquiries
            {
                path: 'inquiries',
                name: 'admin.inquiries.index',
                component: () => import('@/views/admin/Inquiries.vue')
            },
            {
                path: 'inquiries/:id',
                name: 'admin.inquiries.show',
                component: () => import('@/views/admin/inquiries/Show.vue')
            },
            // Visitors
            {
                path: 'visitors',
                name: 'admin.visitors.index',
                component: () => import('@/views/admin/Visitors.vue')
            },
            // Roles & Permissions
            {
                path: 'roles',
                name: 'admin.roles.index',
                component: () => import('@/views/admin/roles/Index.vue'),
                meta: { permission: 'roles.view' }
            },
            {
                path: 'permissions',
                name: 'admin.permissions.index',
                component: () => import('@/views/admin/permissions/Index.vue'),
                meta: { permission: ['permissions.view', 'roles.view'] }
            },
            {
                path: 'users',
                name: 'admin.users.index',
                component: () => import('@/views/admin/users/Index.vue'),
                meta: { permission: 'users.view' }
            },
            // Features Management (إدارة الميزات)
            {
                path: 'features',
                name: 'admin.features.index',
                component: () => import('@/views/admin/features/Index.vue'),
                meta: { masterOnly: true }
            },
            // WMS (Warehouse Management System)
            {
                path: 'wms',
                name: 'admin.wms.index',
                component: () => import('@/views/admin/wms/Index.vue')
            },
            {
                path: 'wms/dashboard',
                name: 'admin.wms.dashboard',
                component: () => import('@/views/admin/wms/Dashboard.vue')
            },
            {
                path: 'wms/warehouses',
                name: 'admin.wms.warehouses.index',
                component: () => import('@/views/admin/wms/Warehouses.vue')
            },
            {
                path: 'wms/warehouses/create',
                name: 'admin.wms.warehouses.create',
                component: () => import('@/views/admin/wms/WarehouseForm.vue')
            },
            {
                path: 'wms/warehouses/:id/edit',
                name: 'admin.wms.warehouses.edit',
                component: () => import('@/views/admin/wms/WarehouseForm.vue')
            },
            {
                path: 'wms/bins',
                name: 'admin.wms.bins.index',
                component: () => import('@/views/admin/wms/Bins.vue')
            },
            // Bin create/edit happens inline via a dialog on the list page
            // (Bins.vue) — there used to be a dedicated form here, but it was
            // an orphaned mock (API calls commented out, fake success toast,
            // a crash on save) that nothing linked to.
            {
                path: 'wms/products',
                name: 'admin.wms.products.index',
                component: () => import('@/views/admin/wms/Products/Index.vue')
            },
            {
                path: 'wms/products/:id/assign',
                name: 'admin.wms.products.assign',
                component: () => import('@/views/admin/wms/Products/Assign.vue')
            },
            {
                path: 'wms/stock/balances',
                name: 'admin.wms.stock.balances',
                component: () => import('@/views/admin/wms/Stock/Balances.vue')
            },
            {
                path: 'wms/stock/organization',
                name: 'admin.wms.stock.organization',
                component: () => import('@/views/admin/wms/Stock/Organization.vue')
            },
            {
                path: 'stock',
                name: 'admin.stock.index',
                component: () => import('@/views/admin/stock/Index.vue')
            },
            {
                path: 'wms/picking',
                name: 'admin.wms.picking.index',
                component: () => import('@/views/admin/wms/PickingLists.vue')
            },
            // Picking-list create happens inline via a dialog on the list page
            // (PickingLists.vue) — there used to be a dedicated form here, but
            // it was an orphaned mock (API calls commented out, fake success
            // toast, a crash on save) that nothing linked to.
            {
                // The picking screen itself. The list page has always linked
                // here, but the route did not exist, so "view" was a dead end
                // and there was nowhere to actually record a pick.
                path: 'wms/picking/:id',
                name: 'admin.wms.picking.show',
                component: () => import('@/views/admin/wms/PickingDetail.vue')
            },
            {
                path: 'wms/packing',
                name: 'admin.wms.packing.index',
                component: () => import('@/views/admin/wms/PackingLists.vue')
            },
            {
                path: 'wms/packing/:id',
                name: 'admin.wms.packing.show',
                component: () => import('@/views/admin/wms/PackingDetail.vue')
            },
            // Packing-list create happens inline via a dialog on the list page
            // (PackingLists.vue) — there used to be a dedicated form here, but
            // it was an orphaned mock (API calls commented out, fake success
            // toast, a crash on save) that nothing linked to.
            {
                path: 'wms/cycle-counts',
                name: 'admin.wms.cycle-counts.index',
                component: () => import('@/views/admin/wms/CycleCounts.vue')
            },
            {
                path: 'wms/transfers',
                name: 'admin.wms.transfers',
                component: () => import('@/views/admin/wms/Transfers.vue')
            },
            {
                path: 'wms/cycle-counts/:id',
                name: 'admin.wms.cycle-counts.show',
                component: () => import('@/views/admin/wms/CycleCountDetail.vue')
            },
            // Cycle-count create happens inline via a dialog on the list page
            // (CycleCounts.vue) — there used to be a dedicated form here, but
            // it was an orphaned mock (API calls commented out, fake success
            // toast, a crash on save) that nothing linked to.
            {
                path: 'wms/performance',
                name: 'admin.wms.performance',
                component: () => import('@/views/admin/wms/Performance.vue')
            },
            // Advanced Analytics
            {
                path: 'analytics',
                name: 'admin.analytics.index',
                component: () => import('@/views/admin/analytics/Index.vue')
            },
            {
                path: 'analytics/sales',
                name: 'admin.analytics.sales',
                component: () => import('@/views/admin/analytics/Sales.vue')
            },
            {
                path: 'analytics/inventory',
                name: 'admin.analytics.inventory',
                component: () => import('@/views/admin/analytics/Inventory.vue')
            },
            {
                path: 'analytics/warehouse',
                name: 'admin.analytics.warehouse',
                component: () => import('@/views/admin/analytics/Warehouse.vue')
            },
            {
                path: 'analytics/financial',
                name: 'admin.analytics.financial',
                component: () => import('@/views/admin/analytics/Financial.vue')
            },
            {
                path: 'analytics/metrics',
                name: 'admin.analytics.metrics',
                component: () => import('@/views/admin/analytics/Metrics.vue')
            },
            {
                path: 'analytics/reports',
                name: 'admin.analytics.reports',
                component: () => import('@/views/admin/analytics/Reports.vue')
            },
            {
                path: 'analytics/dashboards',
                name: 'admin.analytics.dashboards',
                component: () => import('@/views/admin/analytics/Dashboards.vue')
            },
            // Notifications
            {
                path: 'notifications',
                name: 'admin.notifications.index',
                component: () => import('@/views/admin/notifications/Index.vue')
            },
            {
                path: 'notifications/templates',
                name: 'admin.notifications.templates',
                component: () => import('@/views/admin/notifications/Templates.vue')
            },
            {
                path: 'notifications/templates/create',
                name: 'admin.notifications.templates.create',
                component: () => import('@/views/admin/notifications/TemplateForm.vue')
            },
            {
                path: 'notifications/templates/:id/edit',
                name: 'admin.notifications.templates.edit',
                component: () => import('@/views/admin/notifications/TemplateForm.vue')
            },
            {
                path: 'notifications/preferences',
                name: 'admin.notifications.preferences',
                component: () => import('@/views/admin/notifications/Preferences.vue')
            },
            // Workflows
            {
                path: 'workflows',
                name: 'admin.workflows.index',
                component: () => import('@/views/admin/workflows/Index.vue')
            },
            {
                path: 'workflows/create',
                name: 'admin.workflows.create',
                component: () => import('@/views/admin/workflows/Form.vue')
            },
            {
                path: 'workflows/:id',
                name: 'admin.workflows.show',
                component: () => import('@/views/admin/workflows/Show.vue')
            },
            {
                path: 'workflows/:id/edit',
                name: 'admin.workflows.edit',
                component: () => import('@/views/admin/workflows/Form.vue')
            },
            {
                path: 'workflows/:id/steps',
                name: 'admin.workflows.steps',
                component: () => import('@/views/admin/workflows/Steps.vue')
            },
            {
                path: 'workflows/:id/executions',
                name: 'admin.workflows.executions',
                component: () => import('@/views/admin/workflows/Executions.vue')
            },
            // System health dashboard
            {
                path: 'system-health',
                name: 'admin.system-health',
                component: () => import('@/views/admin/system/Diagnostics.vue')
            },
            // Audit Logs
            {
                path: 'audit',
                name: 'admin.audit.index',
                component: () => import('@/views/admin/audit/Index.vue')
            },
            {
                path: 'audit/entity-logs',
                name: 'admin.audit.entity-logs',
                component: () => import('@/views/admin/audit/EntityLogs.vue')
            },
            {
                path: 'audit/user-activity/:id',
                name: 'admin.audit.user-activity',
                component: () => import('@/views/admin/audit/UserActivity.vue')
            },
            {
                path: 'audit/module-logs/:module',
                name: 'admin.audit.module-logs',
                component: () => import('@/views/admin/audit/ModuleLogs.vue')
            },
            {
                path: 'audit/statistics',
                name: 'admin.audit.statistics',
                component: () => import('@/views/admin/audit/Statistics.vue')
            },
            // RMA (Returns Management)
            {
                path: 'rma',
                name: 'admin.rma.index',
                component: () => import('@/views/admin/rma/Index.vue')
            },
            {
                path: 'rma/create',
                name: 'admin.rma.create',
                component: () => import('@/views/admin/rma/Form.vue')
            },
            {
                path: 'rma/credit-notes',
                name: 'admin.credit-notes.index',
                component: () => import('@/views/admin/rma/CreditNotes.vue')
            },
            {
                path: 'rma/:id',
                name: 'admin.rma.show',
                component: () => import('@/views/admin/rma/Show.vue')
            },
            {
                path: 'rma/:id/edit',
                name: 'admin.rma.edit',
                component: () => import('@/views/admin/rma/Form.vue')
            }
        ]
    }
];

const router = createRouter({
    history: createWebHistory(),
    routes
});

// Whether the signed-in account may open an admin page. The feature that
// guards the page is looked up from the path; a path that belongs to no module
// (the dashboard, the profile screens) is always allowed.
// Routes marked `masterOnly` (Features Management) are closed to admins too,
// and the settings route is closed to sales reps (auth.canOpenSettings).
// Every sidebar page also needs its page permission (config/pagePermissions.js),
// and routes with `meta.permission` need that too (any one of a list).
const canAccessAdminPath = (auth, to) => {
    if (to.matched.some(record => record.meta?.customerStatements) && auth.customerStatementsOnly) {
        return true;
    }
    const pagePermission = pagePermissionFor(to.path);
    return auth.canAccessFeature(featureForPath(to.path))
        && (!to.matched.some(record => record.meta?.masterOnly) || auth.isMaster)
        && (!to.matched.some(record => record.meta?.settings) || auth.canOpenSettings)
        && (!pagePermission || auth.can(pagePermission))
        && to.matched.every(record => !record.meta?.permission || auth.can(record.meta.permission));
};

// Navigation guard for authentication
router.beforeEach((to, from) => {
    const requiresAuth = to.matched.some(record => record.meta && record.meta.requiresAuth);
    if (!requiresAuth) return true;

    const auth = useAuthStore();
    const hasToken = !!auth.token;
    const isAuthenticated = auth.isAuthenticated;

    if (requiresAuth && !hasToken) {
        return { path: '/login', query: { redirect: to.fullPath } };
    }

    if (requiresAuth && hasToken && !isAuthenticated) {
        return auth.fetchUser().then(() => {
            if (!auth.isAuthenticated) {
                return { path: '/login', query: { redirect: to.fullPath } };
            }
            if (to.path.startsWith('/admin/') && !canAccessAdminPath(auth, to)) {
                return { path: '/admin/dashboard' };
            }
            return true;
        }).catch(() => ({ path: '/login', query: { redirect: to.fullPath } }));
    }

    if (to.path.startsWith('/admin/') && !canAccessAdminPath(auth, to)) {
        return { path: '/admin/dashboard' };
    }

    return true;
});

router.afterEach((to) => {
    // Delay fadeUp to run after page-fade out-in transition completes.
    // The primary trigger is @after-enter in PublicLayout; this is a safety fallback.
    setTimeout(() => {
        triggerFadeUp();
    }, 350);
});

router.onError((error, to) => {
    console.error('Router error occurred:', error);
    if (error.message.includes('Failed to fetch dynamically imported module') || 
        error.message.includes('error loading dynamically imported module') ||
        error.message.includes('Importing a classmate module') ||
        error.message.includes('dynamic import') ||
        error.name === 'ChunkLoadError') {
        console.warn('Chunk load failed. Force reloading page to fetch latest assets...');
        window.location.href = to.fullPath;
    }
});

export default router;
