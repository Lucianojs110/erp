<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\CashRegister;
use App\Contact;
use App\CustomerGroup;
use App\SellingPriceGroup;
use App\TaxRate;
use App\Transaction;
use App\TransactionSellLine;
use App\User;
use App\Business;
use App\Utils\BusinessUtil;
use App\Utils\ContactUtil;
use App\Utils\ModuleUtil;

use App\Utils\ProductUtil;
use App\Utils\TransactionUtil;
use DB;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;
use Afip;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class SellController extends Controller
{
    /**
     * All Utils instance.
     *
     */
    protected $contactUtil;
    protected $businessUtil;
    protected $transactionUtil;
    protected $productUtil;


    /**
     * Constructor
     *
     * @param ProductUtils $product
     * @return void
     */
    public function __construct(ContactUtil $contactUtil, BusinessUtil $businessUtil, TransactionUtil $transactionUtil, ModuleUtil $moduleUtil, ProductUtil $productUtil)
    {
        $this->contactUtil = $contactUtil;
        $this->businessUtil = $businessUtil;
        $this->transactionUtil = $transactionUtil;
        $this->moduleUtil = $moduleUtil;
        $this->productUtil = $productUtil;

        $this->dummyPaymentLine = [
            'method' => 'cash',
            'amount' => 0,
            'note' => '',
            'card_transaction_number' => '',
            'card_number' => '',
            'card_type' => '',
            'card_holder_name' => '',
            'card_month' => '',
            'card_year' => '',
            'card_security' => '',
            'cheque_number' => '',
            'cheque_bank' => '',
            'cheque_type' => '',
            'cheque_issue_date' => '',
            'cheque_deferral_date' => '',
            'cheque_amount' => '',
            'bank_account_number' => '',
            'is_return' => 0,
            'transaction_no' => ''
        ];
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('sell.create') && !auth()->user()->can('direct_sell.access')) {
            abort(403, 'Unauthorized action.');
        }


        $business_id = request()->session()->get('user.business_id');
        $is_woocommerce = $this->moduleUtil->isModuleInstalled('Woocommerce');
        if (request()->ajax()) {
            $with = [];

            $sells = DB::table('transactions')
                ->leftJoin('contacts', 'transactions.contact_id', '=', 'contacts.id')
                ->leftJoin('cash_register_transactions as crt', 'transactions.id', '=', 'crt.transaction_id')
                ->leftJoin('cash_registers as cr', 'crt.cash_register_id', '=', 'cr.id')
                ->leftJoin('users as u', 'cr.user_id', '=', 'u.id')
                //->leftJoin('transaction_payments as tp', 'transactions.id', '=', 'tp.transaction_id')
                ->leftJoin(
                    DB::raw('(SELECT transaction_id, SUM(IF(is_return = 1,-1*amount,amount)) as total_paid 
                                    FROM transaction_payments GROUP BY transaction_id) as tp'),
                    'transactions.id',
                    '=',
                    'tp.transaction_id'
                )
                ->join(
                    'business_locations AS bl',
                    'transactions.location_id',
                    '=',
                    'bl.id'
                )
                ->leftJoin(
                    'transactions AS SR',
                    'transactions.id',
                    '=',
                    'SR.return_parent_id'
                )
                ->where('transactions.business_id', $business_id)
                ->where('transactions.type', 'sell')
                ->where('transactions.status', 'final')
                ->select(
                    'transactions.id',
                    'transactions.transaction_date',
                    'transactions.is_direct_sale',
                    'transactions.invoice_no',
                    'contacts.name',
                    'cr.user_id',
                    DB::raw("CONCAT(DATE_FORMAT(cr.created_at, '%d/%m/%Y %H:%i'), ' - ', IFNULL(cr.closed_at, 'Abierta')) as crname"),
                    'crt.cash_register_id',
                    DB::raw("CONCAT(COALESCE(surname, ''),' ',COALESCE(first_name, ''),' ',COALESCE(last_name,'')) as cr_user"),
                    'transactions.payment_status',
                    'transactions.final_total',
                    'transactions.tax_amount',
                    'transactions.discount_amount',
                    'transactions.discount_type',
                    'transactions.total_before_tax',
                    'transactions.cae',
                    'transactions.type_invoice',
                    # el codigo comentado debajo esta aca por cuestiones historicas y por las dudas.
                    # la columna total_paid ahora se calcula antes de la query principal y se guarda en la tabla transaction_payments
                    # segunda query hecha para total_paid. A simple vista evita los duplicados en el total pagado para transacciones con pagos multiples.
                    # se chequearon transacciones pagadas y parciales, los calculos entre total y debidos estan bien.
                    # totalmente hardcodeada la solucion pero para calcular la suma del total pagado se respeta el calculo original.
                    /* DB::raw('
                        CASE 
                            WHEN COUNT(tp.transaction_id) > 1 THEN SUM(IF(tp.is_return = 1,-1*tp.amount,tp.amount)) / 2
                            ELSE SUM(IF(tp.is_return = 1,-1*tp.amount,tp.amount))
                            END as total_paid
                    '), */
                    # query original para total_paid (daba duplicado el monto total si habian pagos multiples)
                    # DB::raw('SUM(IF(tp.is_return = 1,-1*tp.amount,tp.amount)) as total_paid'),
                    'tp.total_paid',
                    'bl.name as business_location',
                    DB::raw('COUNT(SR.id) as return_exists'),
                    DB::raw('(SELECT SUM(TP2.amount) FROM transaction_payments AS TP2 WHERE
                        TP2.transaction_id=SR.id ) as return_paid'),
                    DB::raw('COALESCE(SR.final_total, 0) as amount_return'),
                    'SR.id as return_transaction_id'
                );



            $permitted_locations = auth()->user()->permitted_locations();
            if ($permitted_locations != 'all') {
                $sells->whereIn('transactions.location_id', $permitted_locations);
            }

            //Add condition for created_by,used in sales representative sales report
            if (request()->has('created_by')) {
                $created_by = request()->get('created_by');
                if (!empty($created_by)) {
                    $sells->where('transactions.created_by', $created_by);
                }
            }

            if (!empty(request()->input('payment_status'))) {
                $sells->where('transactions.payment_status', request()->input('payment_status'));
            }

            // Log::debug(request()->input());

            if (!empty(request()->input('filtro_factura'))) {
                $sells->where('transactions.type_invoice', request()->input('filtro_factura'));
            }

            // cr_user
            if (!empty(request()->input('cr_user'))) {
                $sells->where('cr.user_id', request()->input('cr_user'));
            }

            if (!empty(request()->input('cash_register_id'))) {
                $sells->where('crt.cash_register_id', request()->input('cash_register_id'));
            }


            //Add condition for location,used in sales representative expense report
            if (request()->has('location_id')) {
                $location_id = request()->get('location_id');
                if (!empty($location_id)) {
                    $sells->where('transactions.location_id', $location_id);
                }
            }

            if (!empty(request()->customer_id)) {
                $customer_id = request()->customer_id;
                $sells->where('contacts.id', $customer_id);
            }


            if (!empty(request()->start_date) && !empty(request()->end_date)) {
                $start = request()->start_date;
                $end =  request()->end_date;
                $sells->whereDate('transactions.transaction_date', '>=', $start)
                    ->whereDate('transactions.transaction_date', '<=', $end);
            } else {
                // limit transactions to the most recent 2 months
                $sells->whereDate('transactions.transaction_date', '>=', Carbon::now()->subMonths(2));
            }

            //Check is_direct sell
            if (request()->has('is_direct_sale')) {
                $is_direct_sale = request()->is_direct_sale;
                if ($is_direct_sale == 0) {
                    $sells->where('transactions.is_direct_sale', 0);
                    $sells->whereNull('transactions.sub_type');
                }
            }

            //Add condition for commission_agent,used in sales representative sales with commission report
            if (request()->has('commission_agent')) {
                $commission_agent = request()->get('commission_agent');
                if (!empty($commission_agent)) {
                    $sells->where('transactions.commission_agent', $commission_agent);
                }
            }

            if ($is_woocommerce) {
                $sells->addSelect('transactions.woocommerce_order_id');
                if (request()->only_woocommerce_sells) {
                    $sells->whereNotNull('transactions.woocommerce_order_id');
                }
            }

            if (!empty(request()->list_for) && request()->list_for == 'service_staff_report') {
                $sells->whereNotNull('transactions.res_waiter_id');
                $sells->leftJoin('users as ss', 'ss.id', '=', 'transactions.res_waiter_id');
                $sells->addSelect(
                    DB::raw('CONCAT(COALESCE(ss.first_name, ""), COALESCE(ss.last_name, "")) as service_staff')
                );
            }

            if (!empty(request()->res_waiter_id)) {
                $sells->where('transactions.res_waiter_id', request()->res_waiter_id);
            }

            if (!empty(request()->input('sub_type'))) {
                $sells->where('transactions.sub_type', request()->input('sub_type'));
            }

            $sells->groupBy('transactions.id');

            if (!empty(request()->suspended)) {
                $is_tables_enabled = $this->transactionUtil->isModuleEnabled('tables');
                $is_service_staff_enabled = $this->transactionUtil->isModuleEnabled('service_staff');
                $with = ['sell_lines'];

                if ($is_tables_enabled) {
                    $with[] = 'table';
                }

                if ($is_service_staff_enabled) {
                    $with[] = 'service_staff';
                }

                $sales = $sells->where('transactions.is_suspend', 1)
                    ->with($with)
                    ->addSelect('transactions.is_suspend', 'transactions.res_table_id', 'transactions.res_waiter_id', 'transactions.additional_notes')
                    ->get();

                return view('sale_pos.partials.suspended_sales_modal')->with(compact('sales', 'is_tables_enabled', 'is_service_staff_enabled'));
            }
            if (!empty($with)) {
                $sells->with($with);
            }

            //$business_details = $this->businessUtil->getDetails($business_id);
            if ($this->businessUtil->isModuleEnabled('subscription')) {
                $sells->addSelect('transactions.is_recurring', 'transactions.recur_parent_id');
            }

            $datatable = Datatables::of($sells)
                ->addColumn(
                    'action',
                    function ($row) {
                        $html = '<div class="btn-group">
                                    <button type="button" class="btn btn-info dropdown-toggle btn-xs" 
                                        data-toggle="dropdown" aria-expanded="false">' .
                            __("messages.actions") .
                            '<span class="caret"></span><span class="sr-only">Toggle Dropdown
                                        </span>
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-right" role="menu">';

                        if (auth()->user()->can("sell.view") || auth()->user()->can("direct_sell.access")) {
                            $html .= '<li><a href="#" data-href="' . action("SellController@show", [$row->id]) . '" class="btn-modal" data-container=".view_modal"><i class="fa fa-external-link" aria-hidden="true"></i> ' . __("messages.view") . '</a></li>';
                        }
                        if (empty($row->cae)) {
                            if ($row->is_direct_sale == 0) {
                                if (auth()->user()->can("sell.update")) {
                                    $html .= '<li><a target="_blank" href="' . action('SellPosController@edit', [$row->id]) . '"><i class="glyphicon glyphicon-edit"></i> ' . __("messages.edit") . '</a></li>';
                                }
                            } else {
                                if (auth()->user()->can("direct_sell.access")) {
                                    $html .= '<li><a target="_blank" href="' . action('SellController@edit', [$row->id]) . '"><i class="glyphicon glyphicon-edit"></i> ' . __("messages.edit") . '</a></li>';
                                }
                            }
                        }
                        if (auth()->user()->can("direct_sell.delete")) {
                            $html .= '<li><a href="' . action('SellPosController@destroy', [$row->id]) . '" class="delete-sale"><i class="fa fa-trash"></i> ' . __("messages.delete") . '</a></li>';
                        }

                        if (auth()->user()->can("sell.view") || auth()->user()->can("direct_sell.access")) {
                            $html .= '<li><a href="#" class="print-invoice" data-href="' . route('sell.printInvoice', [$row->id]) . '"><i class="fa fa-print" aria-hidden="true"></i> ' . __("messages.print") . '</a></li>
                                <li><a href="#" class="print-invoice" data-href="' . route('sell.printInvoice', [$row->id]) . '?package_slip=true"><i class="fa fa-file-text-o" aria-hidden="true"></i> ' . __("lang_v1.packing_slip") . '</a></li>';
                        }
                        $html .= '<li class="divider"></li>';

                        if (
                            $row->payment_status != "paid" &&
                            empty($row->cae) &&
                            (auth()->user()->can("sell.create") || auth()->user()->can("direct_sell.access"))
                        ) {
                            $html .= '<li>
        <a href="#"
           class="update-usd-prices"
           data-id="' . $row->id . '">
            <i class="fa fa-refresh"></i> Actualizar precios
        </a>
    </li>';
                        }

                        if (
                            $row->payment_status != "paid" &&
                            (auth()->user()->can("sell.create") || auth()->user()->can("direct_sell.access"))
                        ) {
                            $html .= '<li>
        <a href="' . action('TransactionPaymentController@addPayment', [$row->id]) . '"
           class="add_payment_modal">
            <i class="fa fa-money"></i> ' . __("purchase.add_payment") . '
        </a>
    </li>';
                        }
                        $html .= '<li><a href="' . action('TransactionPaymentController@show', [$row->id]) . '" class="view_payment_modal"><i class="fa fa-money"></i> ' . __("purchase.view_payments") . '</a></li>';

                        if (auth()->user()->can("sell.create")) {
                            $html .= '<li><a href="' . action('SellController@duplicateSell', [$row->id]) . '"><i class="fa fa-copy"></i> ' . __("lang_v1.duplicate_sell") . '</a></li>

                            <li><a href="' . action('SellReturnController@add', [$row->id]) . '"><i class="fa fa-undo"></i> ' . __("lang_v1.sell_return") . '</a></li>

                            <li><a href="' . action('SellPosController@showInvoiceUrl', [$row->id]) . '" class="view_invoice_url"><i class="fa fa-external-link"></i> ' . __("lang_v1.view_invoice_url") . '</a></li>';
                        }

                        // Imprimir comprobante de devolución
                        if (
                            !empty($row->return_exists) &&
                            !empty($row->return_transaction_id) &&
                            (auth()->user()->can("sell.view") ||
                                auth()->user()->can("direct_sell.access"))
                        ) {
                            $html .= '<li>
        <a href="#" class="print-invoice"
            data-href="' . action('SellReturnController@printInvoice', [$row->return_transaction_id]) . '">
            <i class="fa fa-print"></i> Imprimir devolución
        </a>
    </li>';
                        }

                        if (auth()->user()->can("send_notification")) {
                            $html .= '<li><a href="#" data-href="' . action('NotificationController@getTemplate', ["transaction_id" => $row->id, "template_for" => "new_sale"]) . '" class="btn-modal" data-container=".view_modal"><i class="fa fa-envelope" aria-hidden="true"></i>' . __("lang_v1.new_sale_notification") . '</a></li>';
                        }
                        //factura AFIP//
                        if (empty($row->cae)) {
                            $html .= '<li><a  href="' . action('SellController@afipInvoice', [$row->id]) . '"><i class="glyphicon  glyphicon-ok-sign"></i>Facturar Venta</a></li>';
                            $html .= '</ul></div>';
                        }
                        return $html;
                    }
                )
                ->removeColumn('id')
                ->editColumn(
                    'final_total',
                    '<span class="display_currency final-total" data-currency_symbol="true" data-orig-value="{{$final_total}}">{{$final_total}}</span>'
                )
                ->editColumn(
                    'tax_amount',
                    '<span class="display_currency total-tax" data-currency_symbol="true" data-orig-value="{{$tax_amount}}">{{$tax_amount}}</span>'
                )
                ->editColumn(
                    'total_paid',
                    '<span class="display_currency total-paid" data-currency_symbol="true" data-orig-value="{{$total_paid}}">{{$total_paid}}</span>'
                )
                ->editColumn(
                    'total_before_tax',
                    '<span class="display_currency total_before_tax" data-currency_symbol="true" data-orig-value="{{$total_before_tax}}">{{$total_before_tax}}</span>'
                )
                ->editColumn(
                    'discount_amount',
                    function ($row) {
                        $discount = !empty($row->discount_amount) ? $row->discount_amount : 0;

                        if (!empty($discount) && $row->discount_type == 'percentage') {
                            $discount = $row->total_before_tax * ($discount / 100);
                        }

                        return '<span class="display_currency total-discount" data-currency_symbol="true" data-orig-value="' . $discount . '">' . $discount . '</span>';
                    }
                )
                ->editColumn('transaction_date', '{{@format_datetime($transaction_date)}}')
                //en TransactionPaymentController@show se encuentra la visualizacion de la factura
                ->editColumn(
                    'payment_status',
                    '<a href="{{ action("TransactionPaymentController@show", [$id])}}" class="view_payment_modal payment-status-label no-print" data-orig-value="{{$payment_status}}" data-status-name="{{__(\'lang_v1.\' . $payment_status)}}"><span class="label @payment_status($payment_status)">{{__(\'lang_v1.\' . $payment_status)}}
                        </span></a>
                        <span class="print_section">{{__(\'lang_v1.\' . $payment_status)}}</span>
                        '
                )
                ->addColumn('total_remaining', function ($row) {
                    $total_remaining =  $row->final_total - $row->total_paid;
                    $total_remaining_html = '<strong>' . __('lang_v1.sell_due') . ':</strong> <span class="display_currency payment_due" data-currency_symbol="true" data-orig-value="' . $total_remaining . '">' . $total_remaining . '</span>';

                    if (!empty($row->return_exists)) {
                        $return_due = $row->amount_return - $row->return_paid;
                        $total_remaining_html .= '<br><strong>' . __('lang_v1.sell_return_due') . ':</strong> <a href="' . action("TransactionPaymentController@show", [$row->return_transaction_id]) . '" class="view_purchase_return_payment_modal no-print"><span class="display_currency sell_return_due" data-currency_symbol="true" data-orig-value="' . $return_due . '">' . $return_due . '</span></a><span class="display_currency print_section" data-currency_symbol="true">' . $return_due . '</span>';
                    }
                    return $total_remaining_html;
                })
                /* ->editColumn('afip', function ($row) {

                    if ($row->type_invoice) {

                        $afip = $row->type_invoice;
                    } else {
                        $afip = 'No Registado';
                    }
                    return $afip;
                }) */
                ->editColumn('invoice_no', function ($row) {
                    $invoice_no = $row->invoice_no;
                    if (!empty($row->woocommerce_order_id)) {
                        $invoice_no .= ' <i class="fa fa-wordpress text-primary no-print" title="' . __('lang_v1.synced_from_woocommerce') . '."></i>';
                    }
                    if (!empty($row->return_exists)) {
                        $invoice_no .= ' &nbsp;<small class="label bg-red label-round no-print" title="' . __('lang_v1.some_qty_returned_from_sell') . '"><i class="fa fa-undo"></i></small>';
                    }

                    if (!empty($row->is_recurring)) {
                        $invoice_no .= ' &nbsp;<small class="label bg-red label-round no-print" title="' . __('lang_v1.subscribed_invoice') . '"><i class="fa fa-recycle"></i></small>';
                    }

                    if (!empty($row->recur_parent_id)) {
                        $invoice_no .= ' &nbsp;<small class="label bg-info label-round no-print" title="' . __('lang_v1.subscription_invoice') . '"><i class="fa fa-recycle"></i></small>';
                    }

                    return $invoice_no;
                })
                ->editColumn('cr_user', function ($row) {
                    return $row->cr_user;
                })
                ->setRowAttr([
                    'data-href' => function ($row) {
                        if (auth()->user()->can("sell.view")) {
                            return  action('SellController@show', [$row->id]);
                        } else {
                            return '';
                        }
                    }
                ]);

            $rawColumns = ['final_total', 'crname', 'crt.cash_register_id', 'u_id', 'action', 'total_paid', 'total_remaining', 'cr_user', 'payment_status', 'invoice_no', 'discount_amount', 'tax_amount', 'total_before_tax'];

            return $datatable->rawColumns($rawColumns)
                ->make(true);
        }

        $business_locations = BusinessLocation::forDropdown($business_id, false);
        $customers = Contact::customersDropdown($business_id, false);
        $users = User::forDropdown($business_id, false);
        $cash_registers = CashRegister::forDropdown($business_id);

        return view('sell.index')->with(compact('business_locations', 'customers', 'is_woocommerce', 'users', 'cash_registers'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        if (!auth()->user()->can('direct_sell.access')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        //Check if subscribed or not, then check for users quota
        if (!$this->moduleUtil->isSubscribed($business_id)) {
            return $this->moduleUtil->expiredResponse();
        } elseif (!$this->moduleUtil->isQuotaAvailable('invoices', $business_id)) {
            return $this->moduleUtil->quotaExpiredResponse('invoices', $business_id, action('SellController@index'));
        }

        $walk_in_customer = $this->contactUtil->getWalkInCustomer($business_id);

        $business_details = $this->businessUtil->getDetails($business_id);
        $taxes = TaxRate::forBusinessDropdown($business_id, true, true);

        $business_locations = BusinessLocation::forDropdown($business_id, false, true);
        $bl_attributes = $business_locations['attributes'];
        $business_locations = $business_locations['locations'];

        $default_location = null;
        if (count($business_locations) == 1) {
            foreach ($business_locations as $id => $name) {
                $default_location = $id;
            }
        }

        $commsn_agnt_setting = $business_details->sales_cmsn_agnt;
        $commission_agent = [];
        if ($commsn_agnt_setting == 'user') {
            $commission_agent = User::forDropdown($business_id);
        } elseif ($commsn_agnt_setting == 'cmsn_agnt') {
            $commission_agent = User::saleCommissionAgentsDropdown($business_id);
        }

        $types = [];
        if (auth()->user()->can('supplier.create')) {
            $types['supplier'] = __('report.supplier');
        }
        if (auth()->user()->can('customer.create')) {
            $types['customer'] = __('report.customer');
        }
        if (auth()->user()->can('supplier.create') && auth()->user()->can('customer.create')) {
            $types['both'] = __('lang_v1.both_supplier_customer');
        }
        $customer_groups = CustomerGroup::forDropdown($business_id);

        $payment_line = $this->dummyPaymentLine;
        $payment_types = $this->transactionUtil->payment_types();

        //Selling Price Group Dropdown
        $price_groups = SellingPriceGroup::forDropdown($business_id);

        $default_datetime = $this->businessUtil->format_date('now', true);

        $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);
        if (empty($pos_settings["carries_a_bag"])) {
            $pos_settings["carries_a_bag"] = 0;
        }
        return view('sell.create')
            ->with(compact(
                'business_details',
                'taxes',
                'walk_in_customer',
                'business_locations',
                'bl_attributes',
                'default_location',
                'commission_agent',
                'types',
                'customer_groups',
                'payment_line',
                'payment_types',
                'price_groups',
                'default_datetime',
                'pos_settings'
            ));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {

        if (!auth()->user()->can('sell.view') && !auth()->user()->can('direct_sell.access')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $taxes = TaxRate::where('business_id', $business_id)
            ->pluck('name', 'id');
        $sell = Transaction::where('business_id', $business_id)
            ->where('id', $id)
            ->with(['contact', 'sell_lines' => function ($q) {
                $q->whereNull('parent_sell_line_id')->with(['product' => function ($query) {
                    $query->withTrashed();
                }]);
            }, 'sell_lines.product.unit', 'sell_lines.variations', 'sell_lines.variations.product_variation', 'payment_lines', 'sell_lines.modifiers', 'sell_lines.lot_details', 'tax', 'sell_lines.sub_unit', 'table', 'service_staff', 'sell_lines.service_staff'])
            ->first();

        foreach ($sell->sell_lines as $key => $value) {
            if (!empty($value->sub_unit_id)) {
                $formated_sell_line = $this->transactionUtil->recalculateSellLineTotals($business_id, $value);
                $sell->sell_lines[$key] = $formated_sell_line;
            }
        }

        $payment_types = $this->transactionUtil->payment_types();

        $order_taxes = [];
        if (!empty($sell->tax)) {
            if ($sell->tax->is_tax_group) {
                $order_taxes = $this->transactionUtil->sumGroupTaxDetails($this->transactionUtil->groupTaxDetails($sell->tax, $sell->tax_amount));
            } else {
                $order_taxes[$sell->tax->name] = $sell->tax_amount;
            }
        }
        $sell_lines = $sell->sell_lines();
        $business_details = $this->businessUtil->getDetails($business_id);
        $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);
        $pos_settings["carries_a_bag"] = $sell->carries_a_bag;
        return view('sale_pos.show')
            ->with(compact('taxes', 'sell', 'payment_types', 'order_taxes', 'pos_settings'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        if (!auth()->user()->can('direct_sell.access')) {
            abort(403, 'Unauthorized action.');
        }

        //Check if the transaction can be edited or not.
        $edit_days = request()->session()->get('business.transaction_edit_days');
        if (!$this->transactionUtil->canBeEdited($id, $edit_days)) {
            return back()
                ->with('status', [
                    'success' => 0,
                    'msg' => __('messages.transaction_edit_not_allowed', ['days' => $edit_days])
                ]);
        }

        //Check if return exist then not allowed
        if ($this->transactionUtil->isReturnExist($id)) {
            return back()->with('status', [
                'success' => 0,
                'msg' => __('lang_v1.return_exist')
            ]);
        }

        $business_id = request()->session()->get('user.business_id');

        $business_details = $this->businessUtil->getDetails($business_id);
        $taxes = TaxRate::forBusinessDropdown($business_id, true, true);

        $transaction = Transaction::where('business_id', $business_id)
            ->where('type', 'sell')
            ->findorfail($id);

        $location_id = $transaction->location_id;
        $location_printer_type = BusinessLocation::find($location_id)->receipt_printer_type;

        $sell_details = TransactionSellLine::join(
            'products AS p',
            'transaction_sell_lines.product_id',
            '=',
            'p.id'
        )
            ->leftJoin(
                'variations AS variations',
                'transaction_sell_lines.variation_id',
                '=',
                'variations.id'
            )
            ->leftJoin(
                'product_variations AS pv',
                'variations.product_variation_id',
                '=',
                'pv.id'
            )
            ->leftJoin('variation_location_details AS vld', function ($join) use ($location_id) {
                $join->on('variations.id', '=', 'vld.variation_id')
                    ->where('vld.location_id', '=', $location_id);
            })
            ->leftJoin('units', 'units.id', '=', 'p.unit_id')
            ->where('transaction_sell_lines.transaction_id', $id)
            ->select(
                DB::raw("IF(pv.is_dummy = 0, CONCAT(p.name, ' (', pv.name, ':',variations.name, ')'), p.name) AS product_name"),
                'p.id as product_id',
                'p.enable_stock',
                'p.name as product_actual_name',
                'pv.name as product_variation_name',
                'pv.is_dummy as is_dummy',
                'variations.name as variation_name',
                'variations.sub_sku',
                'p.barcode_type',
                'p.enable_sr_no',
                'variations.id as variation_id',
                'units.short_name as unit',
                'units.allow_decimal as unit_allow_decimal',
                'transaction_sell_lines.tax_id as tax_id',
                'transaction_sell_lines.item_tax as item_tax',
                'transaction_sell_lines.unit_price as default_sell_price',
                'transaction_sell_lines.unit_price_inc_tax as sell_price_inc_tax',
                'transaction_sell_lines.unit_price_before_discount as unit_price_before_discount',
                'transaction_sell_lines.id as transaction_sell_lines_id',
                'transaction_sell_lines.quantity as quantity_ordered',
                'transaction_sell_lines.sell_line_note as sell_line_note',
                'transaction_sell_lines.lot_no_line_id',
                'transaction_sell_lines.line_discount_type',
                'transaction_sell_lines.line_discount_amount',
                'transaction_sell_lines.res_service_staff_id',
                'units.id as unit_id',
                'transaction_sell_lines.sub_unit_id',
                DB::raw('vld.qty_available + transaction_sell_lines.quantity AS qty_available')
            )
            ->get();
        if (!empty($sell_details)) {
            foreach ($sell_details as $key => $value) {
                if ($transaction->status != 'final') {
                    $actual_qty_avlbl = $value->qty_available - $value->quantity_ordered;
                    $sell_details[$key]->qty_available = $actual_qty_avlbl;
                    $value->qty_available = $actual_qty_avlbl;
                }

                $sell_details[$key]->formatted_qty_available = $this->transactionUtil->num_f($value->qty_available);
                $lot_numbers = [];
                if (request()->session()->get('business.enable_lot_number') == 1) {
                    $lot_number_obj = $this->transactionUtil->getLotNumbersFromVariation($value->variation_id, $business_id, $location_id);
                    foreach ($lot_number_obj as $lot_number) {
                        //If lot number is selected added ordered quantity to lot quantity available
                        if ($value->lot_no_line_id == $lot_number->purchase_line_id) {
                            $lot_number->qty_available += $value->quantity_ordered;
                        }

                        $lot_number->qty_formated = $this->transactionUtil->num_f($lot_number->qty_available);
                        $lot_numbers[] = $lot_number;
                    }
                }
                $sell_details[$key]->lot_numbers = $lot_numbers;

                if (!empty($value->sub_unit_id)) {
                    $value = $this->productUtil->changeSellLineUnit($business_id, $value);
                    $sell_details[$key] = $value;
                }

                $sell_details[$key]->formatted_qty_available = $this->transactionUtil->num_f($value->qty_available);
            }
        }

        $commsn_agnt_setting = $business_details->sales_cmsn_agnt;
        $commission_agent = [];
        if ($commsn_agnt_setting == 'user') {
            $commission_agent = User::forDropdown($business_id);
        } elseif ($commsn_agnt_setting == 'cmsn_agnt') {
            $commission_agent = User::saleCommissionAgentsDropdown($business_id);
        }

        $types = [];
        if (auth()->user()->can('supplier.create')) {
            $types['supplier'] = __('report.supplier');
        }
        if (auth()->user()->can('customer.create')) {
            $types['customer'] = __('report.customer');
        }
        if (auth()->user()->can('supplier.create') && auth()->user()->can('customer.create')) {
            $types['both'] = __('lang_v1.both_supplier_customer');
        }
        $customer_groups = CustomerGroup::forDropdown($business_id);

        //Selling Price Group Dropdown
        $price_groups = SellingPriceGroup::forDropdown($business_id);

        $transaction->transaction_date = $this->transactionUtil->format_date($transaction->transaction_date, true);

        $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);

        $waiters = null;
        if ($this->productUtil->isModuleEnabled('service_staff') && !empty($pos_settings['inline_service_staff'])) {
            $waiters = $this->productUtil->serviceStaffDropdown($business_id);
        }

        return view('sell.edit')
            ->with(compact('business_details', 'taxes', 'sell_details', 'transaction', 'commission_agent', 'types', 'customer_groups', 'price_groups', 'pos_settings', 'waiters'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    // public function update(Request $request, $id)
    // {
    //     //
    // }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    // public function destroy($id)
    // {
    //     //
    // }

    /**
     * Display a listing sell drafts.
     *
     * @return \Illuminate\Http\Response
     */
    public function getDrafts()
    {
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('direct_sell.access')) {
            abort(403, 'Unauthorized action.');
        }

        return view('sale_pos.draft');
    }

    /**
     * Display a listing sell quotations.
     *
     * @return \Illuminate\Http\Response
     */
    public function getQuotations()
    {
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('direct_sell.access')) {
            abort(403, 'Unauthorized action.');
        }

        return view('sale_pos.quotations');
    }

    /**
     * Send the datatable response for draft or quotations.
     *
     * @return \Illuminate\Http\Response
     */
    public function getDraftDatables()
    {
        if (request()->ajax()) {
            $business_id = request()->session()->get('user.business_id');
            $is_quotation = request()->only('is_quotation', 0);

            $sells = Transaction::leftJoin('contacts', 'transactions.contact_id', '=', 'contacts.id')
                ->join(
                    'business_locations AS bl',
                    'transactions.location_id',
                    '=',
                    'bl.id'
                )
                ->where('transactions.business_id', $business_id)
                ->where('transactions.type', 'sell')
                ->where('transactions.status', 'draft')
                ->where('is_quotation', $is_quotation)
                ->select(
                    'transactions.id',
                    'transaction_date',
                    'invoice_no',
                    'contacts.name',
                    'bl.name as business_location',
                    'is_direct_sale',
                    'final_total'
                );

            $permitted_locations = auth()->user()->permitted_locations();
            if ($permitted_locations != 'all') {
                $sells->whereIn('transactions.location_id', $permitted_locations);
            }

            if (!empty(request()->start_date) && !empty(request()->end_date)) {
                $start = request()->start_date;
                $end =  request()->end_date;
                $sells->whereDate('transaction_date', '>=', $start)
                    ->whereDate('transaction_date', '<=', $end);
            }
            $sells->groupBy('transactions.id');

            return Datatables::of($sells)
                ->addColumn(
                    'action',
                    '<a href="#" data-href="{{action(\'SellController@show\', [$id])}}" class="btn btn-xs btn-success btn-modal" data-container=".view_modal"><i class="fa fa-external-link" aria-hidden="true"></i> @lang("messages.view")</a>
                    &nbsp;
                    @if($is_direct_sale == 1)
                        <a target="_blank" href="{{action(\'SellController@edit\', [$id])}}" class="btn btn-xs btn-primary"><i class="glyphicon glyphicon-edit"></i>  @lang("messages.edit")</a>
                    @else
                    <a target="_blank" href="{{action(\'SellPosController@edit\', [$id])}}" class="btn btn-xs btn-primary"><i class="glyphicon glyphicon-edit"></i>  @lang("messages.edit")</a>
                    @endif

                    &nbsp; 
                    <a href="#" class="print-invoice btn btn-xs btn-info" data-href="{{route(\'sell.printInvoice\', [$id])}}"><i class="fa fa-print" aria-hidden="true"></i> @lang("messages.print")</a>

                    &nbsp; <a href="{{action(\'SellPosController@destroy\', [$id])}}" class="btn btn-xs btn-danger delete-sale"><i class="fa fa-trash"></i>  @lang("messages.delete")</a>
                    '
                )
                ->removeColumn('id')
                ->editColumn('transaction_date', '{{@format_date($transaction_date)}}')
                ->editColumn(
                    'final_total',
                    '${{$final_total}}'
                )
                ->setRowAttr([
                    'data-href' => function ($row) {
                        if (auth()->user()->can("sell.view")) {
                            return  action('SellController@show', [$row->id]);
                        } else {
                            return '';
                        }
                    }
                ])
                ->rawColumns(['action', 'invoice_no', 'transaction_date'])
                ->make(true);
        }
    }

    /**
     * Creates copy of the requested sale.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function duplicateSell($id)
    {
        if (!auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');
            $user_id = request()->session()->get('user.id');

            $transaction = Transaction::where('business_id', $business_id)
                ->where('type', 'sell')
                ->findorfail($id);
            $duplicate_transaction_data = [];
            foreach ($transaction->toArray() as $key => $value) {
                if (!in_array($key, ['id', 'created_at', 'updated_at'])) {
                    $duplicate_transaction_data[$key] = $value;
                }
            }
            $duplicate_transaction_data['status'] = 'draft';
            $duplicate_transaction_data['payment_status'] = null;
            $duplicate_transaction_data['transaction_date'] =  \Carbon::now();
            $duplicate_transaction_data['created_by'] = $user_id;

            DB::beginTransaction();
            $duplicate_transaction_data['invoice_no'] = $this->transactionUtil->getInvoiceNumber($business_id, 'draft', $duplicate_transaction_data['location_id']);

            //Create duplicate transaction
            $duplicate_transaction = Transaction::create($duplicate_transaction_data);

            //Create duplicate transaction sell lines
            $duplicate_sell_lines_data = [];

            foreach ($transaction->sell_lines as $sell_line) {
                $new_sell_line = [];
                foreach ($sell_line->toArray() as $key => $value) {
                    if (!in_array($key, ['id', 'transaction_id', 'created_at', 'updated_at', 'lot_no_line_id'])) {
                        $new_sell_line[$key] = $value;
                    }
                }

                $duplicate_sell_lines_data[] = $new_sell_line;
            }

            $duplicate_transaction->sell_lines()->createMany($duplicate_sell_lines_data);

            DB::commit();

            $output = [
                'success' => 0,
                'msg' => trans("lang_v1.duplicate_sell_created_successfully")
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile() . "Line:" . $e->getLine() . "Message:" . $e->getMessage());

            $output = [
                'success' => 0,
                'msg' => trans("messages.something_went_wrong")
            ];
        }

        if (!empty($duplicate_transaction)) {
            if ($duplicate_transaction->is_direct_sale == 1) {
                return redirect()->action('SellController@edit', [$duplicate_transaction->id])->with(['status', $output]);
            } else {
                return redirect()->action('SellPosController@edit', [$duplicate_transaction->id])->with(['status', $output]);
            }
        } else {
            abort(404, 'Not Found.');
        }
    }

    public function afipInvoice($id)

    {

        $business_id = request()->session()->get('user.business_id');
        $taxes = TaxRate::where('business_id', $business_id)
            ->pluck('name', 'id');
        $sell = Transaction::where('business_id', $business_id)
            ->where('id', $id)
            ->with(['contact', 'sell_lines' => function ($q) {
                $q->whereNull('parent_sell_line_id');
            }, 'sell_lines.product', 'sell_lines.product.unit', 'sell_lines.variations', 'sell_lines.variations.product_variation', 'payment_lines', 'sell_lines.modifiers', 'sell_lines.lot_details', 'tax', 'sell_lines.sub_unit', 'table', 'service_staff', 'sell_lines.service_staff'])
            ->first();

        foreach ($sell->sell_lines as $key => $value) {
            if (!empty($value->sub_unit_id)) {
                $formated_sell_line = $this->transactionUtil->recalculateSellLineTotals($business_id, $value);
                $sell->sell_lines[$key] = $formated_sell_line;
            }
        }

        $payment_types = $this->transactionUtil->payment_types();

        $order_taxes = [];
        if (!empty($sell->tax)) {
            if ($sell->tax->is_tax_group) {
                $order_taxes = $this->transactionUtil->sumGroupTaxDetails($this->transactionUtil->groupTaxDetails($sell->tax, $sell->tax_amount));
            } else {
                $order_taxes[$sell->tax->name] = $sell->tax_amount;
            }
        }

        $business_details = $this->businessUtil->getDetails($business_id);
        $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);

        return view('sell.afipInvoice')
            ->with(compact('taxes', 'sell', 'payment_types', 'order_taxes', 'pos_settings'));
    }


    public function requestCae(Request $request)
    {
        $id = request('sell_id');

        $business_id = request()->session()->get('user.business_id');
        $taxes = TaxRate::where('business_id', $business_id)
            ->pluck('name', 'id');

        $sell = Transaction::where('business_id', $business_id)
            ->where('id', $id)
            ->with(['contact', 'sell_lines' => function ($q) {
                $q->whereNull('parent_sell_line_id');
            }, 'sell_lines.product', 'sell_lines.product.unit', 'sell_lines.variations', 'sell_lines.variations.product_variation', 'payment_lines', 'sell_lines.modifiers', 'sell_lines.lot_details', 'tax', 'sell_lines.sub_unit', 'table', 'service_staff', 'sell_lines.service_staff'])
            ->first();

        $bussines = Business::where('id', $business_id)->first();

        $business_locations = BusinessLocation::where('id', $sell->location_id)->first();

        $cuit = $business_locations->cuit;
        $punto_venta = $business_locations->punto_venta;

        $ImpNeto = $sell->total_before_tax;

        if ($business_locations->tax_label_1 == 'MONOTRIBUTO') {

            $ImpTotal =  $ImpNeto;
            $ImpTotal = number_format((float)$ImpTotal, 2, '.', '');
            $ImpIVA = 0;
            $CbteTipo = '11';
            $letra = 'C';
        } else {

            if ($sell->contact->iva == 'RESPONSABLE INSCRIPTO') {
                $CbteTipo = '1';
                $letra = 'A';
            } else {
                $CbteTipo = '6';
                $letra = 'B';
            }


            $total10 = $sell->iva10 * 1.105;
            $iva10 = $total10 - $sell->iva10;

            $total21 = $sell->iva21 * 1.21;
            $iva21 = $total21 - $sell->iva21;

            $iva21 = number_format((float)$iva21, 2, '.', '');
            $iva10 = number_format((float)$iva10, 2, '.', '');

            $ImpIVA = $iva10 + $iva21;


            $ImpTotal = $total21 +  $total10;

            $ImpNeto =  $ImpTotal - $ImpIVA;

            $ImpTotal = number_format((float)$ImpTotal, 2, '.', '');

            $ImpNeto = number_format((float)$ImpNeto, 2, '.', '');
        }



        $certPath = base_path($business_locations->url_cert);
        $keyPath = base_path($business_locations->url_key);

        $options = [
            'CUIT' => $business_locations->cuit,
            'production' => True,
            'cert' => $certPath,
            'key' => $keyPath
        ];

        $afip = new Afip($options);

        // Preparar tipo y número de documento del receptor
        $doctipo = 99;
        $docNro = 0;

        // El contacto con ID 1 se considera consumidor final
        if ((int) $sell->contact->id !== 1) {

            $cuitCliente = preg_replace(
                '/\D+/',
                '',
                (string) $sell->contact->tax_number
            );

            if (strlen($cuitCliente) !== 11) {
                return response()->json([
                    'message' => 'El CUIT del cliente es inválido. Debe contener 11 números.',
                ], 422);
            }

            // 80 = CUIT
            $doctipo = 80;
            $docNro = $cuitCliente;

            try {
                $persona = $afip
                    ->RegisterScopeThirteen
                    ->GetTaxpayerDetails($cuitCliente);

                if (empty($persona)) {
                    return response()->json([
                        'message' => 'El CUIT del cliente no se encuentra registrado en AFIP.',
                    ], 422);
                }
            } catch (\Throwable $e) {
                Log::warning('CUIT inválido al registrar factura en AFIP', [
                    'sell_id' => $sell->id,
                    'cuit' => $cuitCliente,
                    'error' => $e->getMessage(),
                ]);

                return response()->json([
                    'message' => 'El CUIT del cliente es inválido o no se encuentra registrado en AFIP.',
                ], 422);
            }
        }

        $last_voucher = $afip->ElectronicBilling->GetLastVoucher($punto_venta, $CbteTipo);
        $numComp = $last_voucher + 1;

        $date = Carbon::now('America/Argentina/Buenos_Aires');
        $date2 = $date->format('Ymd');
        $dateqr = $date->format('Y-m-d');



        if ($business_locations->tax_label_1 == 'MONOTRIBUTO') {


            $data = array(
                'CantReg'     => 1,  // Cantidad de comprobantes a registrar
                'PtoVta'     => $punto_venta,  // Punto de venta
                'CbteTipo'     => 11,  // Tipo de comprobante (ver tipos disponibles) 
                'Concepto'     => 1,  // Concepto del Comprobante: (1)Productos, (2)Servicios, (3)Productos y Servicios
                'DocTipo'     => $doctipo, // Tipo de documento del comprador (99 consumidor final, ver tipos disponibles)
                'DocNro' => (int) $docNro,
                'CbteDesde'     => $numComp,  // Número de comprobante o numero del primer comprobante en caso de ser mas de uno
                'CbteHasta'     => $numComp,  // Número de comprobante o numero del último comprobante en caso de ser mas de uno
                'CbteFch'         => intval($date2), // (Opcional) Fecha del comprobante (yyyymmdd) o fecha actual si es nulo
                'ImpTotal'     => $ImpTotal, // Importe total del comprobante
                'ImpTotConc'     => 0,   // Importe neto no gravado
                'ImpNeto'     => $ImpTotal, // Importe neto gravado
                'ImpOpEx'     => 0,   // Importe exento de IVA
                'ImpIVA'     => 0,  //Importe total de IVA
                'ImpTrib'     => 0,   //Importe total de tributos
                'MonId'     => 'PES', //Tipo de moneda usada en el comprobante (ver tipos disponibles)('PES' para pesos argentinos) 
                'MonCotiz'     => 1,     // Cotización de la moneda usada (1 para pesos argentinos)  

            );
        } else {

            //ambas alicuotas//
            if ($sell->iva10 > 0 and $sell->iva21 > 0) {

                $data = array(
                    'CantReg'     => 1,  // Cantidad de comprobantes a registrar
                    'PtoVta'     => $punto_venta,  // Punto de venta
                    'CbteTipo'     => $CbteTipo,  // Tipo de comprobante (ver tipos disponibles) 
                    'Concepto'     => 1,  // Concepto del Comprobante: (1)Productos, (2)Servicios, (3)Productos y Servicios
                    'DocTipo'     => $doctipo, // Tipo de documento del comprador (99 consumidor final, ver tipos disponibles)
                    'DocNro' => (int) $docNro,
                    'CbteDesde'     => $numComp,  // Número de comprobante o numero del primer comprobante en caso de ser mas de uno
                    'CbteHasta'     => $numComp,  // Número de comprobante o numero del último comprobante en caso de ser mas de uno
                    'CbteFch'         => intval($date2), // (Opcional) Fecha del comprobante (yyyymmdd) o fecha actual si es nulo
                    'ImpTotal'     => $ImpTotal, // Importe total del comprobante
                    'ImpTotConc'     => 0,   // Importe neto no gravado
                    'ImpNeto'     => $ImpNeto, // Importe neto gravado
                    'ImpOpEx'     => 0,   // Importe exento de IVA
                    'ImpIVA'     => $ImpIVA,  //Importe total de IVA
                    'ImpTrib'     => 0,   //Importe total de tributos
                    'MonId'     => 'PES', //Tipo de moneda usada en el comprobante (ver tipos disponibles)('PES' para pesos argentinos) 
                    'MonCotiz'     => 1,     // Cotización de la moneda usada (1 para pesos argentinos)  
                    'Iva'         => array( // (Opcional) Alícuotas asociadas al comprobante

                        array(
                            'Id'         => 4,    // IVA 10.5%
                            'BaseImp'     => $sell->iva10, // Base imponible
                            'Importe'     => $iva10 // Importe 
                        ),

                        array(
                            'Id'         => 5,  // IVA 21% 
                            'BaseImp'     => $sell->iva21, // Base imponible
                            'Importe'     => $iva21 // Importe 
                        )

                    ),
                );
            }


            //Solo 21%//
            if ($sell->iva10 == 0 and $sell->iva21 > 0) {

                $data = array(
                    'CantReg'     => 1,  // Cantidad de comprobantes a registrar
                    'PtoVta'     => $punto_venta,  // Punto de venta
                    'CbteTipo'     => $CbteTipo,  // Tipo de comprobante (ver tipos disponibles) 
                    'Concepto'     => 1,  // Concepto del Comprobante: (1)Productos, (2)Servicios, (3)Productos y Servicios
                    'DocTipo'     => $doctipo, // Tipo de documento del comprador (99 consumidor final, ver tipos disponibles)
                    'DocNro' => (int) $docNro,
                    'CbteDesde'     => $numComp,  // Número de comprobante o numero del primer comprobante en caso de ser mas de uno
                    'CbteHasta'     => $numComp,  // Número de comprobante o numero del último comprobante en caso de ser mas de uno
                    'CbteFch'         => intval($date2), // (Opcional) Fecha del comprobante (yyyymmdd) o fecha actual si es nulo
                    'ImpTotal'     => $ImpTotal, // Importe total del comprobante
                    'ImpTotConc'     => 0,   // Importe neto no gravado
                    'ImpNeto'     => $ImpNeto, // Importe neto gravado
                    'ImpOpEx'     => 0,   // Importe exento de IVA
                    'ImpIVA'     => $ImpIVA,  //Importe total de IVA
                    'ImpTrib'     => 0,   //Importe total de tributos
                    'MonId'     => 'PES', //Tipo de moneda usada en el comprobante (ver tipos disponibles)('PES' para pesos argentinos) 
                    'MonCotiz'     => 1,     // Cotización de la moneda usada (1 para pesos argentinos)  
                    'Iva'         => array( // (Opcional) Alícuotas asociadas al comprobante


                        array(
                            'Id'         => 5,  // IVA 21% 
                            'BaseImp'     => $sell->iva21, // Base imponible
                            'Importe'     => $iva21 // Importe 
                        )

                    )
                );
            }




            //Solo 10.5%//
            if ($sell->iva21 == 0 and $sell->iva10 > 0) {

                $data = array(
                    'CantReg'     => 1,  // Cantidad de comprobantes a registrar
                    'PtoVta'     => $punto_venta,  // Punto de venta
                    'CbteTipo'     => $CbteTipo,  // Tipo de comprobante (ver tipos disponibles) 
                    'Concepto'     => 1,  // Concepto del Comprobante: (1)Productos, (2)Servicios, (3)Productos y Servicios
                    'DocTipo'     => $doctipo, // Tipo de documento del comprador (99 consumidor final, ver tipos disponibles)
                    'DocNro' => (int) $docNro,
                    'CbteDesde'     => $numComp,  // Número de comprobante o numero del primer comprobante en caso de ser mas de uno
                    'CbteHasta'     => $numComp,  // Número de comprobante o numero del último comprobante en caso de ser mas de uno
                    'CbteFch'         => intval($date2), // (Opcional) Fecha del comprobante (yyyymmdd) o fecha actual si es nulo
                    'ImpTotal'     => $ImpTotal, // Importe total del comprobante
                    'ImpTotConc'     => 0,   // Importe neto no gravado
                    'ImpNeto'     => $ImpNeto, // Importe neto gravado
                    'ImpOpEx'     => 0,   // Importe exento de IVA
                    'ImpIVA'     => $ImpIVA,  //Importe total de IVA
                    'ImpTrib'     => 0,   //Importe total de tributos
                    'MonId'     => 'PES', //Tipo de moneda usada en el comprobante (ver tipos disponibles)('PES' para pesos argentinos) 
                    'MonCotiz'     => 1,     // Cotización de la moneda usada (1 para pesos argentinos)  
                    'Iva'         => array( // (Opcional) Alícuotas asociadas al comprobante

                        array(
                            'Id'         => 4,    // IVA 10.5%
                            'BaseImp'     => $sell->iva10, // Base imponible
                            'Importe'     => $iva10 // Importe 
                        ),

                    ),
                );
            }
        }

        Log::info($data);


        $res = $afip->ElectronicBilling->CreateVoucher($data);

        $cae = $res['CAE']; //CAE asignado el comprobante
        $vtocae = $res['CAEFchVto']; //Fecha de vencimiento del CAE (yyyy-mm-dd)

        $sell->cae = $cae;
        $sell->afip_invoice_date = $date2;
        $sell->exp_cae = $vtocae;
        $num_fac = $last_voucher + 1;
        $sell->transaction_date = $date;

        // Formatear el número de factura de AFIP
        $sell->num_invoice_afip = str_pad($punto_venta, 4, "0", STR_PAD_LEFT) . '-' . str_pad($num_fac, 8, "0", STR_PAD_LEFT);


        // Preparar los datos para el QR
        $data = [
            'ver' => 1,  // Versión del formato QR
            'fecha' => $dateqr,  // Fecha de emisión de la factura
            'cuit' => (int)$cuit,  // CUIT del emisor
            'ptoVta' => (int)$punto_venta,  // Punto de venta
            'tipoCmp' => (int)$CbteTipo,  // Tipo de comprobante (Factura, Nota de Crédito, etc.)
            'nroCmp' => (int)$num_fac,  // Número de comprobante
            'importe' => (float)$ImpTotal,  // Importe total
            'moneda' => 'PES',  // Moneda (Pesos)
            'ctz' => 1,  // Cotización (normalmente es 1 para pesos)
            'tipoDocRec' => (int)$doctipo,  // Tipo de documento del receptor (DNI, CUIT, etc.)
            'nroDocRec' => (int)$sell->contact->tax_number,  // Número de documento del receptor (si es numérico)
            'tipoCodAut' => 'E',  // Tipo de código de autorización ('E' para CAE)
            'codAut' => (int)$cae  // CAE (Código de Autorización Electrónico)
        ];


        // Convertir el array a JSON
        $dataJson = json_encode($data);

        // Codificar en base64
        $data64 = "https://www.afip.gob.ar/fe/qr/?p=" . base64_encode($dataJson);

        // Asignar el código QR a la factura
        $sell->qrCode = $data64;
        $sell->type_invoice = $letra;

        $sell->update();

        return (["res" => $res]);
    }

    public function updateUsdPrices($id)
    {
        $business_id = request()->session()->get('user.business_id');

        $transaction = Transaction::where('business_id', $business_id)
            ->where('type', 'sell')
            ->with(['sell_lines' => function ($query) {
                $query->whereNull('parent_sell_line_id');
            }])
            ->findOrFail($id);

        if ($transaction->payment_status === 'paid') {
            return response()->json([
                'success' => false,
                'msg' => 'La venta ya está pagada y no puede actualizarse.'
            ]);
        }

        if (!empty($transaction->cae)) {
            return response()->json([
                'success' => false,
                'msg' => 'La venta ya está facturada y no puede actualizarse.'
            ]);
        }

        $business = Business::findOrFail($business_id);

        $cotizacion = (float) $business->usd_exchange_rate;

        if ($cotizacion <= 0) {
            return response()->json([
                'success' => false,
                'msg' => 'La cotización actual no es válida.'
            ]);
        }

        DB::beginTransaction();

        try {

            $cotizacionAnterior = (float) $transaction->exchange_rate;

            $totalFinal = 0;
            $iva21 = 0;
            $iva10 = 0;
            $iva27 = 0;

            foreach ($transaction->sell_lines as $line) {

                if ((float) $line->unit_price_usd <= 0) {

                    $cantidad = (float) $line->quantity;

                    $precioFinal = (float) $line->unit_price_inc_tax;
                    $precioNeto = (float) $line->unit_price;

                    $totalFinal += round($precioFinal * $cantidad, 2);

                    if ($line->tax_id == 1) {
                        $iva21 += round($precioNeto * $cantidad, 2);
                    } elseif ($line->tax_id == 2) {
                        $iva10 += round($precioNeto * $cantidad, 2);
                    } elseif ($line->tax_id == 3) {
                        $iva27 += round($precioNeto * $cantidad, 2);
                    }

                    continue;
                }

                $variation = DB::table('variations')
                    ->where('id', $line->variation_id)
                    ->first();

                if (!$variation) {
                    continue;
                }

                $margen = (float) ($variation->profit_percent ?? 0);

                // Costo USD + margen
                $precioVentaUsd =
                    $line->unit_price_usd *
                    (1 + ($margen / 100));

                // Precio neto en pesos
                $nuevoPrecioNeto = round(
                    $precioVentaUsd * $cotizacion,
                    2
                );

                // IVA
                $coeficiente = 1;

                if ($line->tax_id == 1) {
                    $coeficiente = 1.21;
                } elseif ($line->tax_id == 2) {
                    $coeficiente = 1.105;
                } elseif ($line->tax_id == 3) {
                    $coeficiente = 1.27;
                }

                $nuevoPrecioFinal = round(
                    $nuevoPrecioNeto * $coeficiente,
                    2
                );

                $itemTax = round(
                    $nuevoPrecioFinal - $nuevoPrecioNeto,
                    2
                );

                $line->unit_price_before_discount = $nuevoPrecioFinal;
                $line->unit_price = $nuevoPrecioNeto;
                $line->unit_price_inc_tax = $nuevoPrecioFinal;
                $line->item_tax = $itemTax;

                $line->save();

                $cantidad = (float) $line->quantity;

                $subtotalFinal = round(
                    $nuevoPrecioFinal * $cantidad,
                    2
                );

                $subtotalNeto = round(
                    $nuevoPrecioNeto * $cantidad,
                    2
                );

                $totalFinal += $subtotalFinal;

                if ($line->tax_id == 1) {
                    $iva21 += $subtotalNeto;
                } elseif ($line->tax_id == 2) {
                    $iva10 += $subtotalNeto;
                } elseif ($line->tax_id == 3) {
                    $iva27 += $subtotalNeto;
                }
            }

            $totalFinal = round($totalFinal, 2);

            $transaction->total_before_tax = $totalFinal;
            $transaction->final_total = $totalFinal;

            $transaction->iva21 = round($iva21, 2);
            $transaction->iva10 = round($iva10, 2);
            $transaction->iva27 = round($iva27, 2);

            $transaction->tax_amount = 0;

            $transaction->exchange_rate = $cotizacion;
            $transaction->exchange_rate_updated_at = now();

            $transaction->save();

            $this->transactionUtil->updatePaymentStatus(
                $transaction->id,
                $transaction->final_total
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'msg' =>
                'Precios actualizados correctamente. Cotización: $' .
                    number_format($cotizacionAnterior, 2, ',', '.') .
                    ' → $' .
                    number_format($cotizacion, 2, ',', '.')
            ]);
        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error(
                'Error actualizando precios USD de venta ' .
                    $id .
                    ': ' .
                    $e->getMessage()
            );

            return response()->json([
                'success' => false,
                'msg' => $e->getMessage()
            ], 500);
        }
    }
}
