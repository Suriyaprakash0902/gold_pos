<?php

/*
 | Permission catalogue. Keys are "module.action". Never reference role names in code – only these keys.
 | 'sensitive' permissions (costs, profit) are highlighted in the permission matrix.
 */
return [
    'modules' => [
        'dashboard' => ['label' => 'Dashboard', 'actions' => ['view' => 'View dashboard']],
        'products' => ['label' => 'Products', 'actions' => [
            'view' => 'View products', 'create' => 'Create products', 'update' => 'Edit products',
            'delete' => 'Delete products', 'view_cost' => 'View purchase cost', 'import' => 'Import / export products',
        ]],
        'categories' => ['label' => 'Categories', 'actions' => ['manage' => 'Manage categories']],
        'purities' => ['label' => 'Purities', 'actions' => ['manage' => 'Manage metals & purities']],
        'metal_rates' => ['label' => 'Metal Rates', 'actions' => [
            'view' => 'View rates', 'create' => 'Enter daily rates', 'update' => 'Correct rates',
            'override' => 'Override rate on bill / approve overrides',
        ]],
        'purchases' => ['label' => 'Purchases', 'actions' => [
            'view' => 'View purchases', 'create' => 'Create purchases', 'update' => 'Edit draft purchases',
            'approve' => 'Approve purchases', 'return' => 'Purchase returns',
        ]],
        'sales' => ['label' => 'Sales', 'actions' => [
            'view' => 'View sales', 'create' => 'Create sales (POS)', 'quick_sale' => 'Quick sale',
            'discount' => 'Give / approve discounts', 'override_rate' => 'Change rate on bill',
            'cancel' => 'Cancel / approve cancellation', 'return' => 'Sales returns', 'refund' => 'Refunds',
            'print' => 'Print invoices', 'reprint' => 'Reprint invoices',
        ]],
        'exchange' => ['label' => 'Old Gold / Silver Exchange', 'actions' => [
            'view' => 'View exchanges', 'create' => 'Create exchanges', 'approve' => 'Approve exchanges',
            'payout' => 'Cash payout for old metal',
        ]],
        'inventory' => ['label' => 'Inventory', 'actions' => [
            'view' => 'View stock', 'adjust' => 'Request stock adjustments', 'approve_adjustment' => 'Approve adjustments',
            'transfer' => 'Create transfers', 'approve_transfer' => 'Approve transfers',
            'stock_count' => 'Physical stock count', 'old_metal' => 'Manage old metal (melting / refining)',
        ]],
        'chit' => ['label' => 'Chit / Savings Schemes', 'actions' => [
            'view' => 'View chit members & passbooks', 'enroll' => 'Enrol customers in a scheme',
            'collect' => 'Collect monthly instalments', 'manage' => 'Create / edit scheme plans',
            'close' => 'Close membership & refund',
        ]],
        'customers' => ['label' => 'Customers', 'actions' => ['view' => 'View customers', 'manage' => 'Create / edit customers', 'view_sensitive' => 'View full mobile / ID details']],
        'suppliers' => ['label' => 'Suppliers', 'actions' => ['view' => 'View suppliers', 'manage' => 'Create / edit suppliers']],
        'payments' => ['label' => 'Payments', 'actions' => ['view' => 'View payments', 'collect' => 'Collect payments', 'refund' => 'Refund / payout', 'supplier_pay' => 'Pay suppliers']],
        'cash_register' => ['label' => 'Cash Register', 'actions' => ['use' => 'Open / close own register', 'approve' => 'Approve register closing', 'view_all' => "View all cashiers' registers"]],
        'expenses' => ['label' => 'Expenses', 'actions' => ['view' => 'View expenses', 'manage' => 'Record expenses']],
        'approvals' => ['label' => 'Approvals', 'actions' => ['view' => 'View approval requests']],
        'reports' => ['label' => 'Reports', 'actions' => [
            'sales' => 'Sales reports', 'purchases' => 'Purchase reports', 'inventory' => 'Inventory reports',
            'profit' => 'Profit reports', 'tax' => 'GST reports', 'exchange' => 'Exchange reports', 'export' => 'Export reports',
        ]],
        'users' => ['label' => 'Users', 'actions' => ['manage' => 'Manage staff users']],
        'roles' => ['label' => 'Roles & Permissions', 'actions' => ['manage' => 'Manage roles']],
        'locations' => ['label' => 'Business Locations', 'actions' => ['manage' => 'Manage locations']],
        'audit_logs' => ['label' => 'Audit Logs', 'actions' => ['view' => 'View audit logs']],
        'settings' => ['label' => 'Settings', 'actions' => ['manage' => 'Business & invoice settings']],
    ],

    'sensitive' => ['products.view_cost', 'reports.profit', 'customers.view_sensitive', 'users.manage', 'roles.manage', 'audit_logs.view'],

    // Default roles seeded for every new business (fully editable copies).
    'default_roles' => [
        'Business Admin' => ['permissions' => '*', 'max_discount_percent' => 100, 'max_rate_override_percent' => 100],
        'Branch Manager' => ['permissions' => [
            'dashboard.*', 'products.*', 'categories.*', 'purities.*', 'metal_rates.*', 'purchases.*', 'sales.*', 'exchange.*',
            'inventory.*', 'customers.*', 'suppliers.*', 'payments.*', 'cash_register.*', 'expenses.*', 'approvals.*',
            'reports.*', 'users.manage', 'audit_logs.view', 'chit.*',
        ], 'max_discount_percent' => 10, 'max_rate_override_percent' => 3],
        'Cashier' => ['permissions' => [
            'dashboard.view', 'products.view', 'metal_rates.view', 'sales.view', 'sales.create', 'sales.quick_sale',
            'sales.discount', 'sales.print', 'exchange.view', 'exchange.create', 'inventory.view', 'customers.view',
            'customers.manage', 'payments.view', 'payments.collect', 'cash_register.use', 'approvals.view',
            'chit.view', 'chit.enroll', 'chit.collect',
        ], 'max_discount_percent' => 2, 'max_rate_override_percent' => 0],
        'Sales Executive' => ['permissions' => [
            'dashboard.view', 'products.view', 'metal_rates.view', 'sales.view', 'sales.create', 'sales.quick_sale',
            'sales.print', 'exchange.view', 'exchange.create', 'inventory.view', 'customers.view', 'customers.manage', 'approvals.view', 'chit.view', 'chit.enroll',
        ], 'max_discount_percent' => 1, 'max_rate_override_percent' => 0],
        'Inventory Manager' => ['permissions' => [
            'dashboard.view', 'products.*', 'categories.manage', 'purities.manage', 'metal_rates.view', 'inventory.*',
            'reports.inventory', 'approvals.view', 'suppliers.view',
        ], 'max_discount_percent' => 0, 'max_rate_override_percent' => 0],
        'Purchase Manager' => ['permissions' => [
            'dashboard.view', 'products.view', 'products.view_cost', 'products.create', 'metal_rates.view', 'purchases.*',
            'suppliers.*', 'inventory.view', 'payments.supplier_pay', 'reports.purchases', 'approvals.view',
        ], 'max_discount_percent' => 0, 'max_rate_override_percent' => 0],
        'Accountant' => ['permissions' => [
            'dashboard.view', 'sales.view', 'purchases.view', 'payments.*', 'expenses.*', 'customers.view', 'suppliers.view',
            'cash_register.view_all', 'cash_register.approve', 'reports.*', 'approvals.view', 'products.view_cost', 'chit.view', 'chit.collect',
        ], 'max_discount_percent' => 0, 'max_rate_override_percent' => 0],
        'Report Viewer' => ['permissions' => ['dashboard.view', 'reports.sales', 'reports.inventory', 'reports.purchases', 'reports.tax', 'reports.exchange'],
            'max_discount_percent' => 0, 'max_rate_override_percent' => 0],
    ],

    // Which permission decides each approval type.
    'approval_permissions' => [
        'discount' => 'sales.discount',
        'rate_override' => 'metal_rates.override',
        'sale_cancel' => 'sales.cancel',
        'refund' => 'sales.refund',
        'stock_adjustment' => 'inventory.approve_adjustment',
        'stock_count' => 'inventory.approve_adjustment',
        'stock_transfer' => 'inventory.approve_transfer',
        'exchange' => 'exchange.approve',
        'purchase' => 'purchases.approve',
        'register_close' => 'cash_register.approve',
        'exchange_payout' => 'exchange.payout',
    ],
];
