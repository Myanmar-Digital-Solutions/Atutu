<?php

namespace App\Modules\Assistant\Support;

/**
 * The built-in guide's own knowledge: every task the Business Suite can actually be
 * asked about, with the steps a person follows and the screen the answer belongs on.
 *
 * It is a `const` on purpose. A help catalogue in `config/` would be served from a
 * cached config file on the server, so a deployed step would keep reading as the old
 * one until someone thought to run `config:clear` — which is exactly how a guide
 * starts lying about a screen it has already moved. Read from code, the guide can
 * only ever describe the build it shipped with.
 *
 * Nothing here is prose an answer is made out of. An entry is a title, the words
 * people actually type for it, ordered steps, and destinations. A question that
 * matches nothing falls back to the capability list rather than to an invention, so
 * the catalogue's honesty is its whole value: it never answers a thing it has not
 * been told, and it cannot be asked to.
 *
 * A destination is never a URL. It names an app, a page and the permission the seat
 * needs, and `GuideLink` turns that into a link only for a person the suite would
 * really let through the door — which is also what makes a renamed page a test
 * failure instead of a silent dead end.
 *
 * `aliases` carry English and Myanmar in the same list regardless of language: the
 * suite asks in whichever script the keyboard is set to, and Zawgyi reaches the
 * server as Zawgyi. `GuideSearch` folds both scripts before comparing, so the
 * spellings below only have to be the words people use.
 */
final class HelpCatalog
{
    /**
     * A task: something to be done, described by what gets clicked.
     *
     * @var array<string, array<string, mixed>>
     */
    public const TASKS = [
        /* ------------------------------------------------------------------
         * People — the roster, the day, and the time away from both.
         * ------------------------------------------------------------------ */
        'add-employee' => [
            'title' => 'Add someone to the employee roster',
            'group' => 'People',
            'aliases' => [
                'file employee', 'add employee', 'new employee', 'new starter', 'hire staff record',
                'employee profile', 'onboard a worker', 'create staff',
                'ဝန်ထမ်းထည့်', 'ဝန်ထမ်းအသစ်', 'ဝန်ထမ်းမှတ်ပုံတင်', 'ဝန်ထမ်း',
            ],
            'steps' => [
                'Open People, then Employees.',
                'Choose Add employee and search the Atutu account by phone number or @username — a person without one is invited as a seat first.',
                'Set the department, branch, reporting manager, job title and start date. The start date is what puts the name on the attendance sheet for that day.',
                'Save. The employee now appears on the roster, in the headcount and in every later attendance and leave record.',
            ],
            'destinations' => [
                ['app' => 'people', 'page' => 'employees', 'permission' => 'employees.manage'],
                ['app' => 'people', 'page' => 'organization', 'permission' => 'employees.view'],
            ],
        ],
        'update-employee' => [
            'title' => 'Correct an employee record',
            'group' => 'People',
            'aliases' => [
                'edit employee', 'change job title', 'wrong department', 'move to another branch',
                'new manager', 'resign someone', 'offboard', 'suspend employee',
                'ဝန်ထမ်းပြင်', 'ဌာနပြောင်း', 'အလုပ်မှထွက်',
            ],
            'steps' => [
                'Open People, then Employees, and choose the person.',
                'Change what is wrong: department, branch, manager, job title, employment type or start date.',
                'A person who has left is offboarded with their last working day rather than deleted, so the attendance and leave they already took stays counted.',
                'Save. Every change is written to the workspace activity trail with the seat that made it.',
            ],
            'destinations' => [
                ['app' => 'people', 'page' => 'employees', 'permission' => 'employees.manage'],
            ],
        ],
        'attendance-day' => [
            'title' => 'Read today’s attendance sheet',
            'group' => 'People',
            'aliases' => [
                'attendance', 'who is in today', 'run attendance day', 'attendance sheet',
                'present today', 'who is absent', 'late today', 'roll call',
                'လာရောက်မှု', 'ရုံးလာသူ', 'မလာသူ', 'ရုံးလာရောက်မှု',
            ],
            'steps' => [
                'Open People, then Attendance.',
                'Pick the day. The sheet lists every employed person, not only those who signed in, so a gap is visible instead of missing.',
                'Each row is one of five states: present, late, on leave, absent, or not in yet today.',
                'The counts above the list are the same five states totalled, and the window they were counted over is named beside them.',
            ],
            'destinations' => [
                ['app' => 'people', 'page' => 'attendance', 'permission' => 'attendance.view'],
                ['app' => 'people', 'page' => 'overview', 'permission' => 'employees.view'],
            ],
        ],
        'correct-punch' => [
            'title' => 'Correct a missed or wrong check-in',
            'group' => 'People',
            'aliases' => [
                'correct a punch', 'forgot to check in', 'fix check in', 'wrong clock time',
                'edit attendance', 'mark attendance manually', 'no punch record',
                'ချိန်မှား', 'တက်ချိန်ပြင်', 'တက်ချိန်မှားပြင်', 'လာရောက်မှုပြင်',
            ],
            'steps' => [
                'Open People, then Attendance, and choose the day that is wrong.',
                'Choose the person’s row and mark the day: the check-in time, the check-out time and a note saying why it was typed rather than punched.',
                'A correction is read as a manager’s mark, so the record shows who moved it and keeps the reason beside it.',
                'The late count updates with the new time — the grace minute rule is applied again, not remembered from before.',
            ],
            'destinations' => [
                ['app' => 'people', 'page' => 'attendance', 'permission' => 'attendance.manage'],
            ],
        ],
        'attendance-settings' => [
            'title' => 'Set the workday, the start time and the late grace',
            'group' => 'People',
            'aliases' => [
                'workday start', 'office time', 'grace period', 'late after', 'work hours',
                'attendance settings', 'change the day start', 'timezone for attendance',
                'ရုံးချိန်', 'အလုပ်ချိန်', 'နောက်ကျချိန်သတ်မှတ်',
            ],
            'steps' => [
                'Open People, then Settings.',
                'Set when the workday starts (read in the workspace’s own timezone), how many hours a full day is, and how many minutes past the start still count as on time.',
                'The grace is capped at 120 minutes: past that a late mark has stopped meaning anything on the day’s sheet.',
                'Save. The change applies from the next read of the sheet — days already counted are recalculated against the new rule rather than frozen.',
            ],
            'destinations' => [
                ['route' => 'suite.settings', 'params' => ['app' => 'people'], 'role' => 'manager', 'label' => 'Open People settings'],
                ['app' => 'people', 'page' => 'attendance', 'permission' => 'attendance.view'],
            ],
        ],
        'request-leave' => [
            'title' => 'Ask for leave',
            'group' => 'People',
            'aliases' => [
                'apply leave', 'request leave', 'take time off', 'book holiday', 'annual leave',
                'sick leave', 'time off request', 'leave form',
                'ခွင့်တောင်း', 'ခွင့်လျှောက်', 'ရုံးပိတ်ခွင့်', 'အနားယူ', 'ခွင့်',
            ],
            'steps' => [
                'Open People, then Leave requests, and choose New request.',
                'Pick the leave type and the first and last day you want to be away. Days are counted inclusive: a Monday-to-Friday request is five days.',
                'Write the reason. It is stored encrypted and shown only to the people allowed to review it.',
                'Send it. The request sits as pending until someone with leave review approves or rejects it.',
            ],
            'destinations' => [
                ['app' => 'people', 'page' => 'leave'],
                ['app' => 'people', 'page' => 'balances', 'permission' => 'employees.view'],
            ],
        ],
        'approve-leave' => [
            'title' => 'Approve or reject a leave request',
            'group' => 'People',
            'aliases' => [
                'approve leave', 'reject leave', 'review leave request', 'accept leave',
                'pending leave', 'leave awaiting approval', 'sign off leave',
                'ခွင့်ခွင့်ပြု', 'ခွင့်သုံးသပ်', 'ခွင့်ငြင်းဆို', 'ခွင့်အတည်ပြု',
            ],
            'steps' => [
                'Open People, then Leave requests. Pending ones wait at the top of that list.',
                'Open the request and read the type, the days it covers and how many are left against that type’s annual allowance.',
                'Approve or reject. An approval counts the days against the year they fall in and puts the person on leave for every day between the two dates.',
                'Rejecting keeps the days unused; the requester sees the decision on their own list.',
            ],
            'destinations' => [
                ['app' => 'people', 'page' => 'leave', 'permission' => 'leave.review'],
                ['app' => 'people', 'page' => 'balances', 'permission' => 'employees.view'],
            ],
        ],
        'leave-types' => [
            'title' => 'Create a leave type or change what it allows',
            'group' => 'People',
            'aliases' => [
                'leave policy', 'add leave type', 'annual allowance', 'paid leave', 'unpaid leave',
                'cap leave days', 'how many days allowed', 'leave entitlement',
                'ခွင့်အမျိုးအစား', 'ခွင့်ရက်သတ်မှတ်', 'ခွင့်မိုးကုတ်',
            ],
            'steps' => [
                'Open People, then Leave requests, and choose Leave types.',
                'Name the type — Annual, Sick, Compassionate — and say whether it is paid.',
                'Set the annual allowance in days, or leave it empty for a type that is not capped.',
                'Switch the type off instead of deleting it once nobody should be able to ask for it again; requests already made against it keep their wording.',
            ],
            'destinations' => [
                ['app' => 'people', 'page' => 'leave', 'permission' => 'leave.types.manage'],
                ['app' => 'people', 'page' => 'balances', 'permission' => 'employees.view'],
            ],
        ],
        'leave-balance' => [
            'title' => 'Check how many leave days are left',
            'group' => 'People',
            'aliases' => [
                'leave balance', 'days left', 'remaining leave', 'entitlement left',
                'annual balance', 'how much leave do i have', 'leave used',
                'ကျန်ခွင့်ရက်', 'ခွင့်ရက်ကျန်', 'ခွင့်ကျန်',
            ],
            'steps' => [
                'Open People, then Leave balances.',
                'Choose the year. A request that straddles New Year is split and charged to both years’ allowances, never to the year it was typed in.',
                'Each type shows the allowance, the days approved, the days still waiting and what remains.',
                'An uncapped type prints a dash for remaining rather than a number, because there is nothing to run out of.',
            ],
            'destinations' => [
                ['app' => 'people', 'page' => 'balances', 'permission' => 'employees.view'],
                ['app' => 'people', 'page' => 'leave'],
            ],
        ],
        'payroll-here' => [
            'title' => 'Pay a person, and where salary money goes',
            'group' => 'People',
            'aliases' => [
                'payroll', 'run payroll', 'pay salary', 'salary', 'salaries', 'payslip', 'wages',
                'pay a person', 'deduction', 'employer contribution', 'salary month', 'pay cycle',
                'လစာ', 'လစာပေး', 'လစာစာရင်း',
            ],
            'steps' => [
                'Payroll is a promised suite app, not one this workspace can open yet — nothing in it runs a pay cycle.',
                'Record the month in Books instead: a bill or a journal entry against the wages account, and it lands in the profit and loss like any other cost.',
                'What a pay run would read is already kept in People — the roster, the attendance day and the leave balances each person has left.',
            ],
            'destinations' => [
                ['app' => 'accounting', 'page' => 'journals', 'permission' => 'ledger.post'],
                ['app' => 'people', 'page' => 'employees', 'permission' => 'employees.view'],
                ['app' => 'people', 'page' => 'balances'],
                ['route' => 'suite.apps', 'label' => 'See which apps this workspace holds'],
            ],
        ],
        'org-structure' => [
            'title' => 'Set up departments, branches and teams',
            'group' => 'People',
            'aliases' => [
                'department', 'branch', 'team', 'office', 'org chart', 'reporting line',
                'add a branch', 'who reports to whom', 'manager',
                'ဌာန', 'ဆိုင်ခွဲ', 'အဖွဲ့', 'အကြီးအကဲ',
            ],
            'steps' => [
                'Open People, then Departments & branches.',
                'Add the department a person works in, and the branch or office they sit at.',
                'Teams group people across departments where the work is shared rather than the reporting line.',
                'Set each employee’s manager on their own profile — the reporting line belongs to the person, not the department.',
            ],
            'destinations' => [
                ['app' => 'people', 'page' => 'organization', 'permission' => 'employees.manage'],
                ['app' => 'people', 'page' => 'employees', 'permission' => 'employees.view'],
            ],
        ],

        /* ------------------------------------------------------------------
         * Books — the ledger, what is owed and what is paid.
         * ------------------------------------------------------------------ */
        'create-invoice' => [
            'title' => 'Send an invoice',
            'group' => 'Books',
            'aliases' => [
                'invoice', 'bill a customer', 'raise invoice', 'create invoice',
                'payment request', 'quote to customer', 'sell on credit',
                'ငွေတောင်းခံလွှာ', 'တောင်းခံ', 'ဘေလ်', 'ငွေတောင်း',
            ],
            'steps' => [
                'Open Books, then Invoices, and choose New invoice.',
                'Pick or create the customer. Every document hangs off a party, so the aged receivable report can name who owes.',
                'Add the lines. Choosing a catalogued item brings in its accounts and its tax rate instead of asking again.',
                'Check the totals — lines, then discount, then tax on the discounted base — and issue it. An issued invoice moves into the ledger and starts being collectable.',
            ],
            'destinations' => [
                ['app' => 'accounting', 'page' => 'invoices', 'permission' => 'documents.create'],
                ['app' => 'accounting', 'page' => 'parties', 'permission' => 'documents.create'],
            ],
        ],
        'record-payment' => [
            'title' => 'Record money received against a document',
            'group' => 'Books',
            'aliases' => [
                'record payment', 'receive payment', 'customer paid', 'part payment',
                'settle invoice', 'money in', 'cash received', 'refund',
                'ငွေလက်ခံ', 'ငွေပေးချေ', 'ငွေရှင်းပြီး', 'ဝင်ငွေ',
            ],
            'steps' => [
                'Open Books, then Payments, and choose Receive.',
                'Enter the amount, the day and the bank or cash account it landed in.',
                'Allocate it against the invoices it settles. One payment can cover several documents, and one document can be settled by several payments.',
                'Save. The invoice is paid when its allocation reaches the total, and the ledger entry posts on the same save.',
            ],
            'destinations' => [
                ['app' => 'accounting', 'page' => 'payments', 'permission' => 'documents.create'],
                ['app' => 'accounting', 'page' => 'invoices', 'permission' => 'documents.create'],
                ['app' => 'accounting', 'page' => 'bank', 'permission' => 'ledger.post'],
            ],
        ],
        'add-party' => [
            'title' => 'Add a customer or supplier',
            'group' => 'Books',
            'aliases' => [
                'customer', 'supplier', 'vendor', 'add party', 'client record',
                'contact details', 'who owes me', 'debtor',
                'ဖောက်သည်', 'ပံ့ပိုးသူ', 'ကုမ္ပဏီဖောက်သည်', 'ဝယ်ယူသူ',
            ],
            'steps' => [
                'Open Books, then Customers & suppliers.',
                'Add the name, the phone or email the shop reaches them on, and the address if documents must carry one.',
                'Say which they are: a customer you invoice, a supplier you bill, or both. A party can hold both roles.',
                'Set a price list on a customer if they are quoted their own rates rather than the shop’s.',
            ],
            'destinations' => [
                ['app' => 'accounting', 'page' => 'parties', 'permission' => 'documents.create'],
            ],
        ],
        'chart-of-accounts' => [
            'title' => 'Change the chart of accounts',
            'group' => 'Books',
            'aliases' => [
                'chart of accounts', 'ledger accounts', 'add account', 'income account',
                'expense account', 'account code', 'opening balance',
                'စာရင်းခေါင်းစဉ်', 'ငွေစာရင်း', 'စာရင်းဖွင့်',
            ],
            'steps' => [
                'Open Books, then Chart of accounts.',
                'Add the account with its code, its type — asset, liability, equity, income or expense — and whether it accepts postings directly.',
                'Leave a system account alone: items, tax and the rounding residual post through the accounts the ledger expects.',
                'An account that already carries postings cannot be deleted; it is closed off so no new line may use it.',
            ],
            'destinations' => [
                ['app' => 'accounting', 'page' => 'accounts', 'permission' => 'ledger.post'],
            ],
        ],
        'journal-entry' => [
            'title' => 'Post a journal entry by hand',
            'group' => 'Books',
            'aliases' => [
                'journal', 'journal entry', 'manual entry', 'double entry',
                'debit credit', 'adjust the books', 'opening entry', 'reversal',
                'စာရင်းသွင်း', 'စာရင်းတိကျ', 'ဂျာနယ်',
            ],
            'steps' => [
                'Open Books, then Journal entries, and choose New.',
                'Give the entry a date and a reason a reader will understand in two years.',
                'Add the lines: an amount on one side, the same amount on the other. The entry refuses to post while the two sides differ.',
                'Post it. A mistake is reversed with a second dated entry rather than edited, because the trail is the point of a ledger.',
            ],
            'destinations' => [
                ['app' => 'accounting', 'page' => 'journals', 'permission' => 'ledger.post'],
            ],
        ],
        'reconcile-bank' => [
            'title' => 'Reconcile a bank or cash account',
            'group' => 'Books',
            'aliases' => [
                'bank reconciliation', 'reconcile', 'bank statement', 'match transactions',
                'clear a transaction', 'cash count', 'unmatched',
                'ဘဏ်စာရင်းညှိ', 'ဘဏ်ငွေစာရင်း', 'ဘဏ်',
            ],
            'steps' => [
                'Open Books, then Bank & cash, and choose the account.',
                'Import or type the statement lines for the period.',
                'Match each line to the payment already in the books. A rule that has proved itself on the same description can be saved so the next one matches itself.',
                'Anything left unmatched stays on the screen as the reconciliation’s work list — the period cannot close with a gap between the bank and the ledger.',
            ],
            'destinations' => [
                ['app' => 'accounting', 'page' => 'bank', 'permission' => 'bank.reconcile'],
            ],
        ],
        'purchase-order' => [
            'title' => 'Raise a purchase order and receive it',
            'group' => 'Books',
            'aliases' => [
                'purchase order', 'po', 'order stock', 'buy from supplier',
                'goods received', 'receive against order', 'grn', 'back order',
                'အမှာစာ', 'ဝယ်ယူရေး', 'ပို့စ်အော်ဒါ', 'ကုန်ပစ္စည်းလက်ခံ',
            ],
            'steps' => [
                'Open Books, then Purchase orders, and choose New.',
                'Pick the supplier and add the lines with their quantities.',
                'Approve it before it is sent, so an unapproved order cannot reach a supplier.',
                'Receive against it line by line. A part-received order keeps the balance outstanding, and the supplier’s bill is entered against what actually arrived.',
            ],
            'destinations' => [
                ['app' => 'accounting', 'page' => 'orders', 'permission' => 'documents.create'],
                ['app' => 'accounting', 'page' => 'bills', 'permission' => 'documents.approve'],
            ],
        ],
        'record-bill' => [
            'title' => 'Record a supplier bill and pay it',
            'group' => 'Books',
            'aliases' => [
                'bill', 'supplier bill', 'expense', 'record cost', 'pay a bill',
                'purchase bill', 'money out', 'utility bill',
                'ကုန်ကျစရိတ်', 'ငွေပေးချေရန်', 'ဘီလ်', 'စရိတ်',
            ],
            'steps' => [
                'Open Books, then Bills, and choose New.',
                'Choose the supplier, the bill date and the due date — the due date is what makes it late.',
                'Add the lines against their expense accounts, or link the bill to the purchase order it belongs to.',
                'Approve it, then pay it from Bills or Payments. The payment settles the bill and moves money out of the bank account it names.',
            ],
            'destinations' => [
                ['app' => 'accounting', 'page' => 'bills', 'permission' => 'documents.create'],
                ['app' => 'accounting', 'page' => 'payments', 'permission' => 'documents.create'],
            ],
        ],
        'tax-period' => [
            'title' => 'Open and file a tax period',
            'group' => 'Books',
            'aliases' => [
                'tax', 'vat', 'gst', 'tax return', 'file tax', 'tax period',
                'tax rate', 'add tax', 'output tax',
                'အခွန်', 'အခွန်တင်သွင်း', 'ကုန်သွယ်အခွန်',
            ],
            'steps' => [
                'Open Books, then Tax periods, and choose the period to prepare.',
                'The figures come from the documents already issued in those dates — a rate is set once, and no invoice needs to be re-typed to be taxed.',
                'Check the collected and the paid sides against the ledger before submitting.',
                'Mark it filed with the date the return actually went in, so the period stops moving and the next one can open.',
            ],
            'destinations' => [
                ['app' => 'accounting', 'page' => 'tax', 'permission' => 'documents.approve'],
                ['route' => 'suite.settings', 'params' => ['app' => 'accounting'], 'role' => 'manager', 'label' => 'Open Books settings'],
            ],
        ],
        'run-report' => [
            'title' => 'Read a report — profit and loss, balance sheet, aged debt',
            'group' => 'Books',
            'aliases' => [
                'profit and loss', 'p and l', 'balance sheet', 'trial balance',
                'aged receivables', 'cash flow', 'report', 'income statement', 'how much did we make',
                'အကျိုးအမြတ်', 'ငွေစာရင်း', 'ငွေစီးဆင်းမှု', 'အစီရင်ခံစာ',
            ],
            'steps' => [
                'Open Books, then choose the report from the Reports group.',
                'Set the period. Trial balance and profit and loss read a range; a balance sheet reads the closing position of one date.',
                'Reports are drawn from posted entries, so a document sitting as a draft changes nothing until it is posted.',
                'Take the export when the numbers need to travel; the export is the same figures the screen is showing.',
            ],
            'destinations' => [
                ['app' => 'accounting', 'page' => 'profit-and-loss', 'permission' => 'ledger.post'],
                ['app' => 'accounting', 'page' => 'trial-balance'],
                ['app' => 'accounting', 'page' => 'aged'],
                ['app' => 'accounting', 'page' => 'balance-sheet'],
            ],
        ],
        'recurring-document' => [
            'title' => 'Set a document to repeat',
            'group' => 'Books',
            'aliases' => [
                'recurring invoice', 'repeat monthly', 'subscription billing', 'auto invoice',
                'every month', 'periodic bill', 'retainer',
                'ထပ်တလဲလ်', 'လစဉ်ပို့', 'ပုံမှန်ငွေတောင်း',
            ],
            'steps' => [
                'Open Books, then Repeating documents, and choose New.',
                'Point it at the customer, the lines and the amount.',
                'Say how often it runs and when the first one is due.',
                'The scheduler writes each occurrence as an ordinary invoice on its due date, so a missed run is visible as a missing document rather than silence.',
            ],
            'destinations' => [
                ['app' => 'accounting', 'page' => 'recurring', 'permission' => 'documents.create'],
            ],
        ],

        /* ------------------------------------------------------------------
         * CRM — the pipeline between a name and a sale.
         * ------------------------------------------------------------------ */
        'add-lead' => [
            'title' => 'Capture a lead',
            'group' => 'CRM',
            'aliases' => [
                'add lead', 'new lead', 'prospect', 'enquiry', 'potential customer',
                'capture contact', 'import leads', 'web form lead',
                'ဖောက်သည်ဖြစ်မည့်သူ', 'မေးမြန်းသူ', 'လီဒ်', 'အသစ်ထည့်',
            ],
            'steps' => [
                'Open CRM, then Leads, and choose New lead.',
                'Give the name, the number or email and where the lead came from — a source is what makes the funnel mean something later.',
                'The lead enters at the first stage of the pipeline its source belongs to.',
                'A lookalike is flagged on the duplicates page so two seats do not work the same person; marking one a duplicate keeps both histories.',
            ],
            'destinations' => [
                ['app' => 'crm', 'page' => 'leads', 'permission' => 'leads.create'],
                ['app' => 'crm', 'page' => 'duplicates', 'permission' => 'leads.duplicates'],
            ],
        ],
        'work-pipeline' => [
            'title' => 'Move a lead or deal through the pipeline',
            'group' => 'CRM',
            'aliases' => [
                'pipeline', 'stage', 'move deal', 'won deal', 'lost deal', 'qualify lead',
                'convert lead to deal', 'sales funnel', 'opportunity',
                'အရောင်းလမ်း', 'အဆင့်ပြောင်း', 'အောင်မြင်သောအရောင်း', 'ဒီးလ်',
            ],
            'steps' => [
                'Open CRM, then Pipeline.',
                'Assign the lead to whoever is working it; an unassigned lead is nobody’s work.',
                'Log the calls, meetings and notes as activities against it, so the next person inherits the story rather than a name.',
                'Convert it into a deal when there is something to sell, then move the deal by stage until it is won or lost. A stage gate blocks the move while what it demands is still missing.',
            ],
            'destinations' => [
                ['app' => 'crm', 'page' => 'pipeline', 'permission' => 'leads.edit'],
                ['app' => 'crm', 'page' => 'deals', 'permission' => 'leads.convert'],
                ['app' => 'crm', 'page' => 'activities'],
            ],
        ],
        'lead-settings' => [
            'title' => 'Change lead statuses, sources and stage gates',
            'group' => 'CRM',
            'aliases' => [
                'lead status', 'source list', 'pipeline settings', 'add a stage',
                'stage gate', 'what a stage demands', 'assignment rule', 'round robin',
                'အဆင့်သတ်မှတ်', 'ရင်းမြစ်', 'စနစ်ချမှတ်',
            ],
            'steps' => [
                'Open CRM, then Leads, and choose Pipeline settings.',
                'Add or retire statuses and sources; a list keeps its history, so an entry is retired rather than deleted.',
                'Set a gate on a stage for what must be known before a deal may enter it.',
                'Assignment rules decide who gets a new lead, so the queue is shared out instead of left for whoever looks first.',
            ],
            'destinations' => [
                ['app' => 'crm', 'page' => 'pipeline', 'permission' => 'leads.settings.manage'],
                ['app' => 'crm', 'page' => 'leads', 'permission' => 'leads.scoring'],
            ],
        ],
        'forecast' => [
            'title' => 'Set targets and read the forecast',
            'group' => 'CRM',
            'aliases' => [
                'forecast', 'sales target', 'quota', 'target', 'pipeline value',
                'how much will we sell', 'expected revenue', 'weighting',
                'ခန့်မှန်းငွေ', 'ပစ်မှတ်', 'ရောင်းအားခန့်မှန်း',
            ],
            'steps' => [
                'Open CRM, then Forecast.',
                'Set what the period is meant to reach, in the workspace’s own currency.',
                'The forecast weighs the open deals by their stage rather than counting them whole — an early lead is not a booked order.',
                'Read the gap between the target and the weighted pipeline as the work still to do this period.',
            ],
            'destinations' => [
                ['app' => 'crm', 'page' => 'forecast', 'permission' => 'deals.forecast'],
                ['app' => 'crm', 'page' => 'funnel'],
            ],
        ],

        /* ------------------------------------------------------------------
         * Desk — the promises a workspace makes and keeps track of.
         * ------------------------------------------------------------------ */
        'new-ticket' => [
            'title' => 'Open a support ticket',
            'group' => 'Desk',
            'aliases' => [
                'ticket', 'support request', 'complaint', 'raise a ticket',
                'customer problem', 'help request', 'report an issue', 'log a case',
                'တိုင်ကြားချက်', 'အကူအညီတောင်း', 'ပြဿနာတင်',
            ],
            'steps' => [
                'Open Desk, then Tickets, and choose New ticket.',
                'Name the customer it belongs to, the subject and what actually went wrong.',
                'Set the priority; the service promise attached to it decides the due time, so a ticket is late by rule rather than by opinion.',
                'A ticket a customer sends from the portal appears in this queue with its own thread already attached.',
            ],
            'destinations' => [
                ['app' => 'desk', 'page' => 'tickets'],
                ['app' => 'desk', 'page' => 'mine'],
            ],
        ],
        'assign-ticket' => [
            'title' => 'Assign, escalate or close a ticket',
            'group' => 'Desk',
            'aliases' => [
                'assign ticket', 'reassign', 'escalate', 'close ticket', 'resolve ticket',
                'who owns this', 'hand over', 'reopen ticket',
                'လွှဲပြောင်း', 'တာဝန်ပေး', 'ဖြေရှင်းပြီး', 'ပိတ်ရန်',
            ],
            'steps' => [
                'Open the ticket from the queue.',
                'Assign it to another agent to move the work; Assigned to me is where each agent starts their day.',
                'Escalate past the priority rules when a ticket needs a decision from above the desk.',
                'Resolve it with a reply, or close it without one when the work is finished somewhere else. A ticket can be reopened, and the thread keeps both passes.',
            ],
            'destinations' => [
                ['app' => 'desk', 'page' => 'tickets', 'permission' => 'tickets.assign'],
                ['app' => 'desk', 'page' => 'mine', 'permission' => 'tickets.close'],
            ],
        ],
        'sla-policy' => [
            'title' => 'Set a service promise and the hours behind it',
            'group' => 'Desk',
            'aliases' => [
                'sla', 'response time', 'resolution time', 'service promise',
                'business hours', 'priority rules', 'breach', 'due in',
                'စံနှုန်း', 'တာဝန်ယူရမည့်အချိန်', 'ဖြေကြားရန်ကြာချိန်',
            ],
            'steps' => [
                'Open Desk, then Service promises.',
                'Add a rule for each priority: how long to a first reply and how long to a resolution.',
                'Say which hours count. A promise made outside working hours is measured from when the desk is open again.',
                'Preview a policy against the live queue before saving it, so a rule change is not discovered as a breach report.',
            ],
            'destinations' => [
                ['app' => 'desk', 'page' => 'sla', 'permission' => 'tickets.escalate'],
                ['app' => 'desk', 'page' => 'reports'],
            ],
        ],
        'canned-answer' => [
            'title' => 'Write an answer worth writing once',
            'group' => 'Desk',
            'aliases' => [
                'canned response', 'reply template', 'macro', 'quick reply',
                'boilerplate', 'saved answer', 'reuse answer',
                'အဖြေပုံစံ', 'မှတ်သားထားသောအဖြေ', 'အမြန်ပြန်ကြား',
            ],
            'steps' => [
                'Open Desk, then Canned answers.',
                'Give it a title, an optional short code to type in the reply box, and the wording.',
                'Any agent can add one; taking somebody else’s wording away needs the manage floor on Desk.',
                'The use count on each row is what tells a team whether the answer earns its keep.',
            ],
            'destinations' => [
                ['app' => 'desk', 'page' => 'canned'],
            ],
        ],

        /* ------------------------------------------------------------------
         * Gold POS — the counter.
         * ------------------------------------------------------------------ */
        'gold-sale' => [
            'title' => 'Sell across the counter',
            'group' => 'Gold POS',
            'aliases' => [
                'sell gold', 'counter sale', 'new sale ticket', 'jewellery sale',
                'make charge', 'gst on gold', 'weight and price',
                'ရွှေရောင်း', 'ရောင်းချ', 'ဆိုင်မှရောင်းချ', 'ငွေရှင်း',
            ],
            'steps' => [
                'Open Gold POS, then Tickets, and start a sale at the bench.',
                'Weigh the piece in the shop’s own weight names and set its fineness against the ladder.',
                'The line reads today’s published rate for that purity; making charges are added per piece, per gram or as a percentage.',
                'Issue the ticket. It posts itself into the Books ledger, which is why a branch report and a trial balance can be the same argument.',
            ],
            'destinations' => [
                ['app' => 'gold-pos', 'page' => 'tickets', 'role' => 'agent'],
                ['app' => 'gold-pos', 'page' => 'rates'],
            ],
        ],
        'gold-rate' => [
            'title' => 'Publish today’s gold rate',
            'group' => 'Gold POS',
            'aliases' => [
                'gold rate', 'price today', 'buy price', 'sell price', 'karat rate',
                'pure rate', 'publish rate', 'change the price', 'fyay',
                'ရွှေဈေး', 'ဈေးနှုန်း', 'ရွှေဈေးကွက်', 'ဈေးကြေညာ',
            ],
            'steps' => [
                'Open Gold POS, then Rates, and choose the side — what the shop pays, or what it sells at.',
                'Enter the price per kyattha for each purity on the ladder. A karat price is always counted against the pure rate for the same day.',
                'Publish it. Sales started before the publish keep the rate they were quoted at; a published rate is never edited behind someone’s ticket.',
                'The rate card is the only place the counter reads its money figures from, so a mistake is corrected by publishing the next one.',
            ],
            'destinations' => [
                ['app' => 'gold-pos', 'page' => 'rates', 'role' => 'agent'],
                ['route' => 'suite.settings', 'params' => ['app' => 'gold-pos'], 'role' => 'manager', 'label' => 'Open Gold POS settings'],
            ],
        ],
        'gold-pawn' => [
            'title' => 'Take a gold pledge and release it',
            'group' => 'Gold POS',
            'aliases' => [
                'pawn', 'pledge', 'collateral', 'loan against gold', 'redeem',
                'auction', 'pawn term', 'interest', 'release the gold',
                'ပေါင်ချိန်း', 'ပေါင်နှံ', 'ရွှေအပ်', 'ပေါင်ဖြေ',
            ],
            'steps' => [
                'Open Gold POS, then Pawn book, and start a pledge.',
                'The shop values the piece at what it would pay for it today, then lends the advance percentage of that — a pledge is not valued at the selling rate.',
                'The term runs from the day it starts, and interest is counted over the days between, in hundredths of a percent a month.',
                'Redeem on repayment, or let it fall due. Held gold is custody rather than stock and is counted apart everywhere it appears.',
            ],
            'destinations' => [
                ['app' => 'gold-pos', 'page' => 'pawns', 'role' => 'agent'],
                ['route' => 'suite.settings', 'params' => ['app' => 'gold-pos'], 'role' => 'manager', 'label' => 'Open Gold POS settings'],
            ],
        ],
        'gold-stock' => [
            'title' => 'Count stock, lots and movements',
            'group' => 'Gold POS',
            'aliases' => [
                'stock', 'inventory', 'lot', 'melt', 'refine', 'movement',
                'add stock', 'stock count', 'weight difference', 'variance',
                'ပစ္စည်းစာရင်း', 'ရွှေလှုပ်ရှားမှု', 'ကုန်ပစ္စည်းရေတွက်',
            ],
            'steps' => [
                'Open Gold POS, then Stock to read what the shop holds, and Lots for each piece’s weight and fineness as it was taken in.',
                'A movement — bought in, melted down, made into a piece, sold — is written by the action that causes it, never typed twice.',
                'A weight is a whole number of micrograms, so a variance is an exact difference rather than a rounding argument.',
                'Movements is the audit trail a stock count is reconciled against.',
            ],
            'destinations' => [
                ['app' => 'gold-pos', 'page' => 'stock', 'role' => 'agent'],
                ['app' => 'gold-pos', 'page' => 'movements'],
                ['app' => 'gold-pos', 'page' => 'lots'],
            ],
        ],

        /* ------------------------------------------------------------------
         * Support — the answers written down once.
         * ------------------------------------------------------------------ */
        'write-article' => [
            'title' => 'Write and publish a help article',
            'group' => 'Support',
            'aliases' => [
                'help article', 'faq', 'knowledge base', 'write article', 'publish article',
                'answer for customers', 'support documentation', 'guide page',
                'အကူအညီဆောင်းပါး', 'မေးမြန်းချက်', 'ဆောင်းပါးရေး', 'အဖြေရေး',
            ],
            'steps' => [
                'Open Support, then Articles, and choose New article.',
                'Put the question in the title, in the words the customer would use.',
                'Write the body, then publish. An article with an empty body is refused rather than left to appear on the portal looking broken.',
                'Published articles on a public shelf appear on the workspace’s own help portal, where a reader’s question and their verdict both come back to the reports page.',
            ],
            'destinations' => [
                ['app' => 'help-center', 'page' => 'articles', 'permission' => 'articles.publish'],
                ['app' => 'help-center', 'page' => 'categories', 'permission' => 'articles.publish'],
                ['app' => 'help-center', 'page' => 'reports'],
            ],
        ],
        'help-categories' => [
            'title' => 'Organise the help library',
            'group' => 'Support',
            'aliases' => [
                'category', 'shelf', 'organise articles', 'reorder categories',
                'hide category', 'public category', 'sections',
                'အကြောင်းအရာ', 'အုပ်စု', 'အမျိုးအစားခွဲ', 'ခေါင်းစဉ်',
            ],
            'steps' => [
                'Open Support, then Categories.',
                'Name the shelf and set the order the library is read in; every new workspace starts with one shelf already on it.',
                'A shelf marked not public is hidden from the portal while staying readable to the team.',
                'A shelf never deletes while an article still sits on it, so the article is moved or retired first.',
            ],
            'destinations' => [
                ['app' => 'help-center', 'page' => 'categories'],
                ['app' => 'help-center', 'page' => 'articles'],
            ],
        ],

        /* ------------------------------------------------------------------
         * The workspace itself — seats, roles, switches and the bill.
         * ------------------------------------------------------------------ */
        'invite-seat' => [
            'title' => 'Invite someone into the workspace',
            'group' => 'Workspace',
            'aliases' => [
                'invite member', 'add user', 'new seat', 'give access to a colleague',
                'add staff login', 'team member', 'hire an admin',
                'ဖိတ်ခေါ်', 'အဖွဲ့ဝင်ထည့်', 'အသုံးပြုခွင့်ပေး', 'ဝန်ထမ်းအကောင့်ဖွင့်',
            ],
            'steps' => [
                'Open Members from the suite menu, then invite by phone number or @username.',
                'Choose the role the person starts in: viewer, agent, manager or admin. Only the owner can hand out ownership, and nobody but the owner can be one.',
                'The invitation waits until they sign in to that account. An accepted seat costs the workspace one paid seat beyond the free allowance.',
            ],
            'destinations' => [
                ['route' => 'suite.members', 'role' => 'admin', 'label' => 'Open Members & roles'],
                ['route' => 'suite.organization', 'role' => 'admin', 'label' => 'Open Organization'],
            ],
        ],
        'change-role' => [
            'title' => 'Change what a seat may do',
            'group' => 'Workspace',
            'aliases' => [
                'change role', 'make someone a manager', 'remove access', 'permissions',
                'restrict a user', 'give manage rights', 'take access away', 'app role',
                'အခွင့်အရေး', 'အဆင့်ပြောင်း', 'တာဝန်ပေး', 'ကန့်သတ်',
            ],
            'steps' => [
                'Open Members, then choose the seat.',
                'Set their workspace role — that is the floor for every app.',
                'Set a different role on one app alone when the person runs Books while staying an agent elsewhere. An app role both narrows and raises the floor, and ownership is never granted per app.',
                'Removing a seat takes their access on the spot; their records and audit entries stay with the workspace.',
            ],
            'destinations' => [
                ['route' => 'suite.members', 'role' => 'admin', 'label' => 'Open Members & roles'],
            ],
        ],
        'open-app' => [
            'title' => 'Switch a suite app on or off',
            'group' => 'Workspace',
            'aliases' => [
                'enable app', 'turn on crm', 'disable app', 'which apps do i have',
                'install app', 'open books', 'add another app',
                'အက်ပ်ဖွင့်', 'အက်ပ်ပိတ်', 'အပလ်ကေးရှင်း', 'ဆော့ဖ်ဝဲ',
            ],
            'steps' => [
                'Open All apps from the suite menu.',
                'Switch the app on. Every app still has to be part of the plan the workspace pays for — the switch says what the workspace uses, the plan says what it may.',
                'Switching an app off closes its screens but keeps its records; reopening it returns to the same data.',
                'An app that is on but not in the plan shows why on its tile, and Plans is where that is settled.',
            ],
            'destinations' => [
                ['route' => 'suite.apps', 'label' => 'Open All apps'],
                ['route' => 'suite.plans', 'label' => 'Open Plans & billing'],
            ],
        ],
        'subscribe-plan' => [
            'title' => 'Buy or renew a suite plan',
            'group' => 'Workspace',
            'aliases' => [
                'plan', 'pricing', 'subscribe', 'pay for the suite', 'upgrade',
                'renew', 'cancel subscription', 'which apps does my plan include', 'bill',
                'အစီအစဉ်', 'ကြေးပေးသွင်း', 'အခကြေးငွေ', 'ငွေပေးချေမှု', 'စာချုပ်',
            ],
            'steps' => [
                'Open Plans & billing.',
                'Compare what each plan sells — the plan is the only thing that opens an app, so an owner’s role cannot.',
                'Subscribing debits one period from the Atutu wallet and opens the apps that plan covers, with the records already inside them.',
                'A renewal extends the current period; cancelling leaves the suite open until the paid period runs out and closes it after.',
            ],
            'destinations' => [
                ['route' => 'suite.plans', 'label' => 'Open Plans & billing'],
            ],
        ],
        'rename-workspace' => [
            'title' => 'Change the workspace name, timezone or currency',
            'group' => 'Workspace',
            'aliases' => [
                'workspace name', 'company details', 'timezone', 'currency', 'business address',
                'change the logo', 'brand colours', 'working hours',
                'ကုမ္ပဏီအမည်', 'အချိန်ဇုန်', 'ငွေကြေး', 'လိပ်စာ',
            ],
            'steps' => [
                'Open Organization.',
                'Set the name a seat sees, the timezone attendance days are cut on, and the currency every document is quoted in.',
                'The currency is what money figures are printed with — it is not a conversion, so change it before the first document is issued rather than after.',
                'Branding and the public help portal are set from the same page where the workspace is described.',
            ],
            'destinations' => [
                ['route' => 'suite.organization', 'role' => 'admin', 'label' => 'Open Organization'],
            ],
        ],
        'customer-portal' => [
            'title' => 'Give a customer a link to their own statement',
            'group' => 'Books',
            'aliases' => [
                'portal', 'customer login', 'statement link', 'share invoice',
                'what do they owe', 'self service', 'portal page', 'public books',
                'ဖောက်သည်စာမျက်နှာ', 'စာရင်းကြည့်', 'စာရင်းကြည့်ရန်', 'အများသုံး',
            ],
            'steps' => [
                'Open Books, then the customer’s own party record.',
                'Issue a portal link. It is a signed address for one party, not an account, and it can be revoked without touching their documents.',
                'The link shows that customer their own invoices, what is paid and what is overdue — never another party’s rows.',
                'A published portal page also carries the shop’s own list, so the same address can serve the price list and the statement.',
            ],
            'destinations' => [
                ['app' => 'accounting', 'page' => 'parties', 'permission' => 'documents.create'],
            ],
        ],
    ];

    /**
     * How a figure on a screen is arrived at. These answers quote the window and the
     * rule the screen used, taken from the service that computed them, so a number on
     * a dashboard and the guide’s explanation of it cannot be two different arguments.
     *
     * `facts` names which live figures an entry needs; `LiveAnswers` produces both the
     * number and the sentence describing how it was counted. A definition with no
     * live figure left in the build is a test failure, not a stale paragraph.
     *
     * @var array<string, array<string, mixed>>
     */
    public const DEFINITIONS = [
        'on-leave-today' => [
            'title' => 'Why the On leave figure says what it says',
            'group' => 'People',
            'aliases' => [
                'on leave count', 'why does on leave say', 'on leave today', 'number on leave',
                'who is on leave', 'leave count is wrong', 'on leave meaning',
                'ခွင့်ယူနေသူ', 'ခွင့်ရက်စာရင်း',
            ],
            'facts' => ['on_leave'],
            'destinations' => [
                ['app' => 'people', 'page' => 'leave'],
                ['app' => 'people', 'page' => 'overview'],
            ],
        ],
        'attendance-counts' => [
            'title' => 'What present, late, absent and on leave each mean',
            'group' => 'People',
            'aliases' => [
                'present late absent', 'why is it marked absent', 'late count', 'absent today',
                'who counts as present', 'attendance meaning', 'not in yet', 'on leave or absent',
                'လာရောက်မှုအရေအတွက်', 'မလာသည်', 'နောက်ကျသည်',
            ],
            'facts' => ['attendance_day'],
            'destinations' => [
                ['app' => 'people', 'page' => 'attendance', 'permission' => 'attendance.view'],
                ['route' => 'suite.settings', 'params' => ['app' => 'people'], 'role' => 'manager', 'label' => 'Open People settings'],
            ],
        ],
        'leave-days' => [
            'title' => 'Why the days charged differ from the days requested',
            'group' => 'People',
            'aliases' => [
                'requested days', 'chargeable days', 'days counted', 'leave days calculation',
                'why five days', 'weekend counted', 'leave allowance used', 'balance calculation',
                'ခွင့်ရက်တွက်နည်း', 'ရက်ပေါင်း', 'ခွင့်ရက်တွက်',
            ],
            'facts' => ['leave_days'],
            'destinations' => [
                ['app' => 'people', 'page' => 'balances', 'permission' => 'employees.view'],
                ['app' => 'people', 'page' => 'leave', 'permission' => 'leave.review'],
            ],
        ],
        'document-totals' => [
            'title' => 'How an invoice total is worked out, and in what currency',
            'group' => 'Books',
            'aliases' => [
                'invoice total', 'grand total', 'tax calculation', 'how tax is applied',
                'rounding', 'currency used', 'discount and tax', 'why the total differs', 'mmk rounding',
                'ငွေတောင်းခံလွှာပေါင်းလဒ်', 'အခွန်တွက်နည်း', 'ငွေကြေးအမျိုးအစား',
            ],
            'facts' => ['document_totals'],
            'destinations' => [
                ['app' => 'accounting', 'page' => 'invoices', 'permission' => 'documents.create'],
                ['app' => 'accounting', 'page' => 'trial-balance'],
            ],
        ],
    ];

    /**
     * Which entry explains which live figure.
     *
     * The Guide answers "who is on leave" with a number and answers "why does On
     * leave say 1" with the rule behind that number. Both names point here so the
     * two answers cannot send the reader to different screens.
     *
     * @var array<string, string>
     */
    private const FACT_ENTRIES = [
        'on_leave' => 'on-leave-today',
        'attendance_day' => 'attendance-counts',
        'leave_days' => 'leave-days',
        'document_totals' => 'document-totals',
        'my_leave_balance' => 'leave-balance',
    ];

    /**
     * What a seat can ask this guide about, grouped for the fallback answer.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function grouped(): array
    {
        $groups = [];

        foreach (self::all() as $key => $entry) {
            $groups[$entry['group']][] = ['key' => $key, 'title' => $entry['title']];
        }

        return $groups;
    }

    /**
     * Every entry, tasks and definitions together, keyed the way the responder returns it.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        $out = [];

        foreach (self::TASKS as $key => $entry) {
            $out[$key] = $entry + ['key' => $key, 'kind' => 'task', 'facts' => []];
        }

        foreach (self::DEFINITIONS as $key => $entry) {
            $out[$key] = $entry + ['key' => $key, 'kind' => 'definition', 'facts' => []];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /**
     * The catalogue entry that owns a live figure, so a number and its how-to
     * answer come from one place and point at the same doors.
     *
     * @return array<string, mixed>|null
     */
    public static function factEntry(string $fact): ?array
    {
        $key = self::FACT_ENTRIES[$fact] ?? null;

        return $key === null ? null : self::get($key);
    }

    /**
     * The words worth typing, in the order the empty thread shows them.
     *
     * Five, because that is what fits a phone without pushing the input off screen,
     * and every one of them is a question this build can actually answer.
     *
     * @return list<string>
     */
    public static function suggestions(): array
    {
        return [
            'How do I approve a leave request?',
            'Why does On leave say 1?',
            'How do I send an invoice?',
            'How do I run payroll?',
            'How many people are on leave today?',
        ];
    }
}
