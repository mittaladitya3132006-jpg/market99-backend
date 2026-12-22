<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Oracle Cloud API Credentials & Endpoints Configuration
    |--------------------------------------------------------------------------
    */

    'base_url' => env('ORACLE_BASE_URL', 'https://m99-iaeqiz-test.fa.ocs.oraclecloud.com'),
    'username' => env('ORACLE_USERNAME', 'prashant.bhardwaj'),
    'password' => env('ORACLE_PASSWORD', ''),


     'receiving_employee_id' => env('ORACLE_RECEIVING_EMPLOYEE_ID'),
    // REST Resources
    'endpoints' => [
        'hub_organizations'    => '/crmRestApi/resources/11.13.18.05/hubOrganizations',
        'set_id_assignments'  => '/fscmRestApi/resources/11.13.18.05/setIdAssignmentsBusinessUnit',
        'receivables_invoices' => '/fscmRestApi/resources/11.13.18.05/receivablesInvoices',
    ],

    // SOAP WSDL Services
    'soap_services' => [
        'customer_account'            => '/crmService/CustomerAccountService?WSDL',
        'receivables_customer_profile' => '/fscmService/ReceivablesCustomerProfileService?WSDL',
    ],

    // Default Business Configuration
    'defaults' => [
        'business_unit'      => env('ORACLE_BUSINESS_UNIT', 'M99 BU'),
        'set_code'           => env('ORACLE_SET_CODE', 'M99_IND_BU'),
        'created_by_module'  => 'HZ_WS',
        'party_usage_code'   => 'EXTERNAL_LEGAL_ENTITY',
        'transaction_source' => 'POS_B2B',
        'transaction_type'   => 'B2B & Wholesale POS',
        'currency_code'      => 'INR',
        
        // GL Code Combinations
        'revenue_account'    => env('ORACLE_REVENUE_ACCOUNT', '10.10702002.00.00.000.410105.00.0000.0000'),
        'receivable_account' => env('ORACLE_RECEIVABLE_ACCOUNT', '10.10902003.00.00.000.120301.00.0000.0000'),
    ],
];
