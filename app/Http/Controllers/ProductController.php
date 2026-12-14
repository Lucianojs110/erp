<?php

namespace App\Http\Controllers;

use App\Brands;
use App\Business;
use App\BusinessLocation;
use App\Category;
use App\Http\Requests\ProductStoreRequest;
use App\Product;
use App\ProductVariation;
use App\PurchaseLine;
use App\SellingPriceGroup;
use App\TaxRate;
use App\Unit;
use App\Utils\ModuleUtil;
use App\Utils\ProductUtil;
use App\Variation;
use App\VariationGroupPrice;

use App\VariationLocationDetails;
use App\VariationTemplate;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use Illuminate\Support\Facades\Storage;
use Yajra\DataTables\Facades\DataTables;

class ProductController extends Controller
{
    /**
     * All Utils instance.
     *
     */
    protected $productUtil;
    protected $moduleUtil;

    private $barcode_types;

    /**
     * Constructor
     *
     * @param ProductUtils $product
     * @return void
     */
    public function __construct(ProductUtil $productUtil, ModuleUtil $moduleUtil)
    {
        $this->productUtil = $productUtil;
        $this->moduleUtil = $moduleUtil;

        //barcode types
        $this->barcode_types = $this->productUtil->barcode_types();
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index() //Testeado
    {
        if (!auth()->user()->can('product.view') && !auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = request()->session()->get('user.business_id');
        $selling_price_group_count = SellingPriceGroup::countSellingPriceGroups($business_id);

        if (request()->ajax()) {
            $products = Product::leftJoin('brands', 'products.brand_id', '=', 'brands.id')
                ->join('units', 'products.unit_id', '=', 'units.id')
                ->leftJoin('categories as c1', 'products.category_id', '=', 'c1.id')
                ->leftJoin('categories as c2', 'products.sub_category_id', '=', 'c2.id')
                ->leftJoin('tax_rates', 'products.tax', '=', 'tax_rates.id')
                ->leftJoin('variation_location_details as vld', 'vld.product_id', '=', 'products.id')
                ->join('variations as v', 'v.product_id', '=', 'products.id')
                ->where('products.business_id', $business_id)
                ->where('products.type', '!=', 'modifier')
                ->select(
                    'products.id',
                    'products.name as product',
                    'products.type',
                    'products.manages_packages',
                    'products.weight',
                    'products.length',
                    'c1.name as category',
                    'c2.name as sub_category',
                    'units.actual_name as unit',
                    'brands.name as brand',
                    'tax_rates.name as tax',
                    'products.sku',
                    'products.image',
                    'products.enable_stock',
                    'products.is_inactive',
                    DB::raw('SUM(vld.qty_available) as current_stock'),
                    DB::raw('MAX(v.sell_price_inc_tax) as max_price'),
                    DB::raw('MIN(v.sell_price_inc_tax) as min_price')
                )->groupBy('products.id');

            $type = request()->get('type', null);
            if (!empty($type)) {
                $products->where('products.type', $type);
            }

            $category_id = request()->get('category_id', null);
            if (!empty($category_id)) {
                $products->where('products.category_id', $category_id);
            }

            $brand_id = request()->get('brand_id', null);
            if (!empty($brand_id)) {
                $products->where('products.brand_id', $brand_id);
            }

            $unit_id = request()->get('unit_id', null);
            if (!empty($unit_id)) {
                $products->where('products.unit_id', $unit_id);
            }

            $tax_id = request()->get('tax_id', null);
            if (!empty($tax_id)) {
                $products->where('products.tax', $tax_id);
            }

            return Datatables::of($products)
                ->filter(function ($query) {
                    $search = request()->input('search.value', '');

                    if (trim($search) !== '') {
                        $words = preg_split('/\s+/', trim($search));

                        foreach ($words as $word) {
                            $query->where('products.name', 'LIKE', '%' . $word . '%');
                        }
                    }
                })
                ->addColumn(
                    'action',
                    function ($row) use ($selling_price_group_count) {
                        $html =
                            '<div class="btn-group">
                            <button type="button" class="btn btn-info dropdown-toggle btn-xs" data-toggle="dropdown" aria-expanded="false">' . __("messages.actions") . '<span class="caret"></span><span class="sr-only">Toggle Dropdown</span>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-right" role="menu">
                                <li><a href="' . action('LabelsController@show') . '?product_id=' . $row->id . '" data-toggle="tooltip" title="Print Barcode/Label"><i class="fa fa-barcode"></i> ' . __('barcode.labels') . '</a></li>';

                        if (auth()->user()->can('product.view')) {
                            $html .=
                                '<li><a href="' . action('ProductController@view', [$row->id]) . '" class="view-product"><i class="fa fa-eye"></i> ' . __("messages.view") . '</a></li>';
                        }

                        if (auth()->user()->can('product.update')) {
                            $html .=
                                '<li><a href="' . action('ProductController@edit', [$row->id]) . '"><i class="glyphicon glyphicon-edit"></i> ' . __("messages.edit") . '</a></li>';
                        }

                        if (auth()->user()->can('product.delete')) {
                            $html .=
                                '<li><a href="' . action('ProductController@destroy', [$row->id]) . '" class="delete-product"><i class="fa fa-trash"></i> ' . __("messages.delete") . '</a></li>';
                        }

                        if ($row->is_inactive == 1) {
                            $html .=
                                '<li><a href="' . action('ProductController@activate', [$row->id]) . '" class="activate-product"><i class="fa fa-circle-o"></i> ' . __("lang_v1.reactivate") . '</a></li>';
                        }

                        $html .= '<li class="divider"></li>';

                        if (auth()->user()->can('product.create')) {
                            if (auth()->user()->can('product.create')) {
                                if ($row->enable_stock == 1) {
                                    $html .=
                                        '<li>
                <a href="#"
                    data-href="' .
                                        route(
                                            'products.edit-current-stock',
                                            ['product_id' => $row->id]
                                        ) .
                                        '"
                    class="add-opening-stock"
                >
                    <i class="fa fa-database"></i> ' .
                                        __("lang_v1.add_edit_opening_stock") .
                                        '</a>
            </li>';
                                }

                                if ($selling_price_group_count > 0) {
                                    $html .=
                                        '<li><a href="' .
                                        action('ProductController@addSellingPrices', [$row->id]) .
                                        '"><i class="fa fa-money"></i> ' .
                                        __("lang_v1.add_selling_price_group_prices") .
                                        '</a></li>';
                                }

                                $html .=
                                    '<li><a href="' .
                                    action('ProductController@create', ['d' => $row->id]) .
                                    '"><i class="fa fa-copy"></i> ' .
                                    __("lang_v1.duplicate_product") .
                                    '</a></li>';
                            }
                            '<li><a href="' . action('ProductController@create', ["d" => $row->id]) . '"><i class="fa fa-copy"></i> ' . __("lang_v1.duplicate_product") . '</a></li>';
                        }

                        $html .= '</ul></div>';

                        return $html;
                    }
                )
                ->editColumn('product', function ($row) {
                    $product = $row->is_inactive == 1 ? $row->product . ' <span class="label bg-gray">Inactive
                        </span>' : $row->product;
                    return $product;
                })
                ->editColumn('image', function ($row) {
                    return '<div style="display: flex;"><img src="' . $row->image_url . '" alt="Product image" class="product-thumbnail-small"></div>';
                })
                ->editColumn('type', '@lang("lang_v1." . $type)')
                ->addColumn('mass_delete', function ($row) {
                    return  '<input type="checkbox" class="row-select" value="' . $row->id . '">';
                })
                ->editColumn('current_stock', function ($row) {
                    if (
                        (int) $row->enable_stock !== 1 ||
                        $row->type === 'variable'
                    ) {
                        return '--';
                    }

                    $currentStock = (float) ($row->current_stock ?? 0);

                    $formattedStock = rtrim(
                        rtrim(
                            number_format($currentStock, 2, ',', '.'),
                            '0'
                        ),
                        ','
                    );

                    if (
                        (bool) $row->manages_packages &&
                        !empty($row->weight) &&
                        !empty($row->length)
                    ) {
                        $weightPerMeter = (float) str_replace(
                            ',',
                            '.',
                            $row->weight
                        );

                        $length = (float) str_replace(
                            ',',
                            '.',
                            $row->length
                        );

                        $weightPerPackage = $weightPerMeter * $length;

                        if ($weightPerPackage > 0) {
                            $exactPackages = $currentStock / $weightPerPackage;

                            /*
         * Se redondea primero para evitar casos como
         * 7.999999999 que floor() convertiría en 7.
         */
                            $packages = max(
                                0,
                                (int) floor(round($exactPackages, 6))
                            );

                            return sprintf(
                                '%d %s (%s %s)',
                                $packages,
                                $packages === 1
                                    ? __('product.package')
                                    : __('product.packages'),
                                $formattedStock,
                                $row->unit
                            );
                        }
                    }

                    return $formattedStock . ' ' . $row->unit;
                })
                ->addColumn(
                    'price',
                    '<div style="white-space: nowrap;"><span class="display_currency" data-currency_symbol="true">{{$min_price}}</span> @if($max_price != $min_price && $type == "variable") -  <span class="display_currency" data-currency_symbol="true">{{$max_price}}</span>@endif </div>'
                )
                ->setRowAttr([
                    'data-href' => function ($row) {
                        if (auth()->user()->can("product.view")) {
                            return  action('ProductController@view', [$row->id]);
                        } else {
                            return '';
                        }
                    }
                ])
                ->rawColumns(['action', 'image', 'mass_delete', 'product', 'price'])
                ->make(true);
        }

        $rack_enabled = (request()->session()->get('business.enable_racks') || request()->session()->get('business.enable_row') || request()->session()->get('business.enable_position'));

        $categories = Category::forDropdown($business_id);

        $brands = Brands::forDropdown($business_id);

        $units = Unit::forDropdown($business_id);

        $tax_dropdown = TaxRate::forBusinessDropdown($business_id, false);
        $taxes = $tax_dropdown['tax_rates'];

        $business_locations = BusinessLocation::forDropdown($business_id, true);

        return view('product.index')
            ->with(compact(
                'rack_enabled',
                'categories',
                'brands',
                'units',
                'taxes',
                'business_locations'
            ));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        //Check if subscribed or not, then check for products quota
        if (!$this->moduleUtil->isSubscribed($business_id)) {
            return $this->moduleUtil->expiredResponse();
        } elseif (!$this->moduleUtil->isQuotaAvailable('products', $business_id)) {
            return $this->moduleUtil->quotaExpiredResponse('products', $business_id, action('ProductController@index'));
        }

        $categories = Category::where('business_id', $business_id)
            ->where('parent_id', 0)
            ->pluck('name', 'id');
        $brands = Brands::where('business_id', $business_id)
            ->pluck('name', 'id');
        $units = Unit::forDropdown($business_id, true, false);
        $tax_dropdown = TaxRate::forBusinessDropdown($business_id, true, true);
        $taxes = $tax_dropdown['tax_rates'];
        $tax_attributes = $tax_dropdown['attributes'];

        $barcode_types = $this->barcode_types;
        $barcode_default =  $this->productUtil->barcode_default();

        $default_profit_percent = Business::where('id', $business_id)->value('default_profit_percent');

        //Get all business locations
        $business_locations = BusinessLocation::forDropdown($business_id);

        //Duplicate product
        $duplicate_product = null;
        $rack_details = null;

        $sub_categories = [];
        if (!empty(request()->input('d'))) {
            $duplicate_product = Product::where('business_id', $business_id)->find(request()->input('d'));
            $duplicate_product->name .= ' (copy)';

            if (!empty($duplicate_product->category_id)) {
                $sub_categories = Category::where('business_id', $business_id)
                    ->where('parent_id', $duplicate_product->category_id)
                    ->pluck('name', 'id')
                    ->toArray();
            }

            //Rack details
            if (!empty($duplicate_product->id)) {
                $rack_details = $this->productUtil->getRackDetails($business_id, $duplicate_product->id);
            }
        }

        $selling_price_group_count = SellingPriceGroup::countSellingPriceGroups($business_id);

        $module_form_parts = $this->moduleUtil->getModuleData('product_form_part');

        return view('product.create')
            ->with(compact('categories', 'brands', 'units', 'taxes', 'barcode_types', 'default_profit_percent', 'tax_attributes', 'barcode_default', 'business_locations', 'duplicate_product', 'sub_categories', 'rack_details', 'selling_price_group_count', 'module_form_parts'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(ProductStoreRequest $request) // Testeado
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request
                ->session()
                ->get('user.business_id');

            /*
         * Campos generales del producto.
         *
         * Se eliminaron los cuatro campos personalizados
         * porque ya no están presentes en el formulario.
         */
            $form_fields = [
                'name',
                'brand_id',
                'unit_id',
                'category_id',
                'tax',
                'type',
                'barcode_type',
                'sku',
                'alert_quantity',
                'tax_type',

                'weight',
                'length',
                'measurement_type',
                'manages_packages',

                'product_description',
                'hasMayorista',
            ];

            /*
         * Agrega campos proporcionados por módulos externos.
         */
            $module_form_fields = $this->moduleUtil
                ->getModuleFormField('product_form_fields');

            if (!empty($module_form_fields)) {
                $form_fields = array_merge(
                    $form_fields,
                    $module_form_fields
                );
            }

            $product_details = $request->only($form_fields);

            /*
         * Determina si el producto maneja piezas.
         */
            $product_details['manages_packages'] =
                (int) $request->input('manages_packages', 0) === 1
                ? 1
                : 0;

            /*
         * Tipo de medida:
         *
         * linear  = peso por metro lineal
         * surface = peso por metro cuadrado
         */
            $measurement_type = $request->input(
                'measurement_type',
                'linear'
            );

            if (
                !in_array(
                    $measurement_type,
                    ['linear', 'surface'],
                    true
                )
            ) {
                $measurement_type = 'linear';
            }

            $product_details['measurement_type'] =
                $measurement_type;

            /*
         * Por defecto no se guarda peso ni medida cuando
         * el producto no maneja piezas.
         */
            $product_details['weight'] = null;
            $product_details['length'] = null;

            /*
         * Procesa peso y medida de la pieza.
         */
            if ($product_details['manages_packages'] === 1) {
                $weight_per_measure =
                    $this->productUtil->num_uf(
                        $request->input('weight')
                    );

                $piece_measure =
                    $this->productUtil->num_uf(
                        $request->input('length')
                    );

                if ($weight_per_measure <= 0) {
                    return redirect()
                        ->back()
                        ->withInput()
                        ->withErrors([
                            'weight' =>
                            'Debes ingresar el peso por unidad de medida.',
                        ]);
                }

                if ($piece_measure <= 0) {
                    return redirect()
                        ->back()
                        ->withInput()
                        ->withErrors([
                            'length' =>
                            'Debes ingresar el largo o la superficie de la pieza.',
                        ]);
                }

                $product_details['weight'] =
                    $weight_per_measure;

                $product_details['length'] =
                    $piece_measure;
            }

            /*
         * IMEI o número de serie queda desactivado.
         */
            $product_details['enable_sr_no'] = 0;

            /*
         * Datos internos del negocio y usuario.
         */
            $product_details['business_id'] =
                $business_id;

            $product_details['created_by'] = $request
                ->session()
                ->get('user.id');

            /*
         * Manejo de stock.
         */
            $product_details['enable_stock'] =
                !empty($request->input('enable_stock')) &&
                $request->input('enable_stock') == 1
                ? 1
                : 0;

            $product_details['alert_quantity'] =
                !empty($product_details['alert_quantity'])
                ? $product_details['alert_quantity']
                : 0;

            /*
         * Subcategoría.
         */
            if (!empty($request->input('sub_category_id'))) {
                $product_details['sub_category_id'] =
                    $request->input('sub_category_id');
            }

            /*
         * SKU temporal hasta poder generar uno automático.
         */
            if (empty($product_details['sku'])) {
                $product_details['sku'] = ' ';
            }

            /*
         * Vencimiento del producto.
         */
            $expiry_enabled = $request
                ->session()
                ->get('business.enable_product_expiry');

            if (
                !empty($request->input('expiry_period_type')) &&
                !empty($request->input('expiry_period')) &&
                !empty($expiry_enabled) &&
                $product_details['enable_stock'] == 1
            ) {
                $product_details['expiry_period_type'] =
                    $request->input('expiry_period_type');

                $product_details['expiry_period'] =
                    $this->productUtil->num_uf(
                        $request->input('expiry_period')
                    );
            }

            /*
         * Imagen del producto.
         */
            $product_details['image'] =
                $this->productUtil->uploadFile(
                    $request,
                    'image',
                    config('constants.product_img_path')
                );

            DB::beginTransaction();

            /*
         * Crear producto.
         */
            $product = Product::create($product_details);

            /*
         * Generar SKU automático.
         */
            if (empty(trim($request->input('sku')))) {
                $sku = $this->productUtil
                    ->generateProductSku($product->id);

                $product->sku = $sku;
                $product->save();
            }

            /*
         * Producto simple.
         */
            if ($product->type == 'single') {
                /*
             * Crea la variación usando la lógica original.
             */
                $this->productUtil->createSingleProductVariation(
                    $product->id,
                    $product->sku,
                    $request->input('single_dpp'),
                    $request->input('single_dpp_inc_tax'),
                    $request->input('profit_percent'),
                    $request->input('single_dsp'),
                    $request->input('single_dsp_inc_tax'),
                    $request->input('precioMayorista'),
                    $request->input('cantidadMayorista')
                );

                /*
             * Determina si utiliza precio base en USD.
             */
                $purchase_price_in_usd =
                    !empty($request->input(
                        'purchase_price_in_usd'
                    )) &&
                    $request->input(
                        'purchase_price_in_usd'
                    ) == 1;

                /*
             * Obtiene la variación recién creada.
             */
                $variation = Variation::where(
                    'product_id',
                    $product->id
                )
                    ->whereNull('deleted_at')
                    ->firstOrFail();

                if ($purchase_price_in_usd) {
                    $default_purchase_price_usd =
                        $this->productUtil->num_uf(
                            $request->input(
                                'single_dpp_usd'
                            )
                        );

                    if ($default_purchase_price_usd <= 0) {
                        throw new \InvalidArgumentException(
                            'El precio de compra en dólares debe ser mayor que cero.'
                        );
                    }

                    $variation->default_purchase_price_usd =
                        $default_purchase_price_usd;
                } else {
                    /*
                 * En el modo tradicional en pesos se guarda NULL.
                 */
                    $variation->default_purchase_price_usd =
                        null;
                }

                $usdChanged = $variation->isDirty('default_purchase_price_usd');

                $variation->save();

                if ($usdChanged) {
                    $this->updateDueSalesUsdPrice($business_id, $variation);
                }
            } elseif ($product->type == 'variable') {
                /*
             * Producto variable.
             */
                if (
                    !empty($request->input(
                        'product_variation'
                    ))
                ) {
                    $input_variations =
                        $request->input(
                            'product_variation'
                        );

                    $this->productUtil
                        ->createVariableProductVariations(
                            $product->id,
                            $input_variations
                        );
                }
            }

            /*
         * Detalles de rack, fila y posición.
         */
            $product_racks = $request->get(
                'product_racks',
                null
            );

            if (!empty($product_racks)) {
                $this->productUtil->addRackDetails(
                    $business_id,
                    $product->id,
                    $product_racks
                );
            }

            DB::commit();

            $output = [
                'success' => 1,
                'msg' => __('product.product_added_success'),
            ];
        } catch (\Exception $e) {
            DB::rollBack();

            Log::emergency(
                'File:' . $e->getFile() .
                    ' Line:' . $e->getLine() .
                    ' Message:' . $e->getMessage()
            );

            $output = [
                'success' => 0,
                'msg' => __('messages.something_went_wrong'),
            ];

            return redirect('products')
                ->with('status', $output);
        }

        /*
     * Guardar y agregar stock de apertura.
     */
        if (
            $request->input('submit_type') ==
            'submit_n_add_opening_stock'
        ) {
            return redirect()->action(
                'OpeningStockController@add',
                [
                    'product_id' => $product->id,
                ]
            );
        }

        /*
     * Guardar y agregar precios de grupos.
     */
        if (
            $request->input('submit_type') ==
            'submit_n_add_selling_prices'
        ) {
            return redirect()->action(
                'ProductController@addSellingPrices',
                [
                    $product->id,
                ]
            );
        }

        /*
     * Guardar y crear otro producto.
     */
        if (
            $request->input('submit_type') ==
            'save_n_add_another'
        ) {
            return redirect()
                ->action('ProductController@create')
                ->with('status', $output);
        }

        return redirect('products')
            ->with('status', $output);
    }
    /**
     * Display the specified resource.
     *
     * @param  \App\Product  $product
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        if (!auth()->user()->can('product.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $details = $this->productUtil->getRackDetails($business_id, $id, true);

        return view('product.show')->with(compact('details'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $categories = Category::where('business_id', $business_id)
            ->where('parent_id', 0)
            ->pluck('name', 'id');
        $brands = Brands::where('business_id', $business_id)
            ->pluck('name', 'id');
        $units = Unit::forDropdown($business_id, true, false);

        $tax_dropdown = TaxRate::forBusinessDropdown($business_id, true, true);
        $taxes = $tax_dropdown['tax_rates'];
        $tax_attributes = $tax_dropdown['attributes'];

        $barcode_types = $this->barcode_types;

        $product = Product::where('business_id', $business_id)
            ->where('id', $id)
            ->first();

        $sub_categories = [];

        $sub_categories = Category::where('business_id', $business_id)
            ->where('parent_id', $product->category_id)
            ->pluck('name', 'id')
            ->toArray();

        $sub_categories = ["" => "None"] + $sub_categories;

        $default_profit_percent = Business::where('id', $business_id)->value('default_profit_percent');

        //Get all business locations
        $business_locations = BusinessLocation::forDropdown($business_id);
        //Rack details
        $rack_details = $this->productUtil->getRackDetails($business_id, $id);

        $selling_price_group_count = SellingPriceGroup::countSellingPriceGroups($business_id);

        $module_form_parts = $this->moduleUtil->getModuleData('product_form_part');

        return view('product.edit')
            ->with(compact('categories', 'brands', 'units', 'taxes', 'tax_attributes', 'barcode_types', 'product', 'sub_categories', 'default_profit_percent', 'business_locations', 'rack_details', 'selling_price_group_count', 'module_form_parts'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id) // Testeado
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request
                ->session()
                ->get('user.business_id');

            $product_details = $request->only([
                'name',
                'brand_id',
                'unit_id',
                'category_id',
                'tax',
                'barcode_type',
                'sku',
                'alert_quantity',
                'tax_type',
                'weight',
                'manages_packages',
                'product_custom_field1',
                'product_custom_field2',
                'product_custom_field3',
                'product_custom_field4',
                'product_description',
                'hasMayorista',
            ]);

            $product_details['manages_packages'] =
                (int) $request->input('manages_packages', 0) === 1
                ? 1
                : 0;

            $product_details['weight'] = null;

            if ($product_details['manages_packages'] === 1) {
                $weightPerPackage = $this->productUtil->num_uf(
                    $request->input('weight')
                );

                if ($weightPerPackage <= 0) {
                    return redirect()
                        ->back()
                        ->withInput()
                        ->withErrors([
                            'weight' => __('product.weight_per_package_required'),
                        ]);
                }

                $product_details['weight'] = $weightPerPackage;
            }

            DB::beginTransaction();

            /*
         * Busca el producto dentro del negocio actual.
         */
            $product = Product::where('business_id', $business_id)
                ->where('id', $id)
                ->with(['product_variations'])
                ->firstOrFail();

            /*
         * Campos agregados por módulos.
         */
            $module_form_fields = $this->moduleUtil
                ->getModuleFormField('product_form_fields');

            if (!empty($module_form_fields)) {
                foreach ($module_form_fields as $column) {
                    $product->$column = $request->input($column);
                }
            }

            /*
         * Datos generales del producto.
         */
            $product->name = $product_details['name'];
            $product->brand_id = $product_details['brand_id'];
            $product->unit_id = $product_details['unit_id'];
            $product->category_id = $product_details['category_id'];
            $product->tax = $product_details['tax'];
            $product->barcode_type = $product_details['barcode_type'];
            $product->sku = $product_details['sku'];
            $product->alert_quantity =
                !empty($product_details['alert_quantity'])
                ? $product_details['alert_quantity']
                : 0;

            $product->tax_type = $product_details['tax_type'];
            $product->weight = $product_details['weight'];

            $product->manages_packages =
                $product_details['manages_packages'];


            /*
         * Precio mayorista.
         */
            if (
                !empty($request->input('hasMayorista')) &&
                $request->input('hasMayorista') == 1
            ) {
                $product->hasMayorista = 1;
            } else {
                $product->hasMayorista = 0;
            }

            /*
         * Control de stock.
         */
            if (
                !empty($request->input('enable_stock')) &&
                $request->input('enable_stock') == 1
            ) {
                $product->enable_stock = 1;
            } else {
                $product->enable_stock = 0;
            }

            /*
         * Subcategoría.
         */
            if (!empty($request->input('sub_category_id'))) {
                $product->sub_category_id =
                    $request->input('sub_category_id');
            } else {
                $product->sub_category_id = null;
            }

            /*
         * Vencimiento.
         */
            $expiry_enabled = $request
                ->session()
                ->get('business.enable_product_expiry');

            if (!empty($expiry_enabled)) {
                if (
                    !empty($request->input('expiry_period_type')) &&
                    !empty($request->input('expiry_period')) &&
                    $product->enable_stock == 1
                ) {
                    $product->expiry_period_type =
                        $request->input('expiry_period_type');

                    $product->expiry_period =
                        $this->productUtil->num_uf(
                            $request->input('expiry_period')
                        );
                } else {
                    $product->expiry_period_type = null;
                    $product->expiry_period = null;
                }
            }

            $product->length = $this->productUtil->num_uf(
                $request->input('length')
            );


            /*
         * Número de serie o IMEI.
         */
            if (
                !empty($request->input('enable_sr_no')) &&
                $request->input('enable_sr_no') == 1
            ) {
                $product->enable_sr_no = 1;
            } else {
                $product->enable_sr_no = 0;
            }

            /*
         * Imagen.
         */
            $file_name = $this->productUtil->uploadFile(
                $request,
                'image',
                config('constants.product_img_path')
            );

            if (!empty($file_name)) {
                $product->image = $file_name;
            }

            $product->save();

            /*
         * Actualización de producto único.
         */
            if (
                $product->type == 'single' &&
                !empty($request->input('single_variation_id'))
            ) {
                $single_data = $request->only([
                    'single_variation_id',
                    'single_dpp',
                    'single_dpp_inc_tax',
                    'single_dsp_inc_tax',
                    'profit_percent',
                    'single_dsp',
                    'cantidadMayorista',
                    'precioMayorista',
                    'single_dpp_usd',
                ]);

                /*
             * Verifica que la variación pertenezca al producto.
             */
                $variation = Variation::where(
                    'id',
                    $single_data['single_variation_id']
                )
                    ->where('product_id', $product->id)
                    ->firstOrFail();

                $variation->sub_sku = $product->sku;

                $variation->default_purchase_price =
                    $this->productUtil->num_uf(
                        $single_data['single_dpp']
                    );

                $variation->dpp_inc_tax =
                    $this->productUtil->num_uf(
                        $single_data['single_dpp_inc_tax']
                    );

                $variation->profit_percent =
                    $this->productUtil->num_uf(
                        $single_data['profit_percent']
                    );

                $variation->default_sell_price =
                    $this->productUtil->num_uf(
                        $single_data['single_dsp']
                    );

                $variation->sell_price_inc_tax =
                    $this->productUtil->num_uf(
                        $single_data['single_dsp_inc_tax']
                    );

                /*
             * Datos mayoristas.
             */
                $variation->cantidadMayorista =
                    !empty($single_data['cantidadMayorista'])
                    ? $this->productUtil->num_uf(
                        $single_data['cantidadMayorista']
                    )
                    : null;

                $variation->precioMayorista =
                    !empty($single_data['precioMayorista'])
                    ? $this->productUtil->num_uf(
                        $single_data['precioMayorista']
                    )
                    : null;

                /*
             * Determina si el producto utiliza precio base en USD.
             */
                $purchase_price_in_usd =
                    !empty($request->input('purchase_price_in_usd')) &&
                    $request->input('purchase_price_in_usd') == 1;

                if ($purchase_price_in_usd) {
                    $default_purchase_price_usd =
                        $this->productUtil->num_uf(
                            $request->input('single_dpp_usd')
                        );

                    if ($default_purchase_price_usd <= 0) {
                        throw new \InvalidArgumentException(
                            'El precio de compra en dólares debe ser mayor que cero.'
                        );
                    }

                    $variation->default_purchase_price_usd =
                        $default_purchase_price_usd;
                } else {
                    /*
                 * Si trabaja manualmente en pesos, queda NULL.
                 * De esta forma no será actualizado por el futuro Job.
                 */
                    $variation->default_purchase_price_usd = null;
                }

                $variation->save();
            } elseif ($product->type == 'variable') {
                /*
             * Actualiza variaciones existentes.
             */
                $input_variations_edit = $request->get(
                    'product_variation_edit'
                );

                if (!empty($input_variations_edit)) {
                    $this->productUtil
                        ->updateVariableProductVariations(
                            $product->id,
                            $input_variations_edit
                        );
                }

                /*
             * Agrega variaciones nuevas.
             */
                $input_variations = $request->input(
                    'product_variation'
                );

                if (!empty($input_variations)) {
                    $this->productUtil
                        ->createVariableProductVariations(
                            $product->id,
                            $input_variations
                        );
                }
            }

            /*
         * Agrega datos de estanterías.
         */
            $product_racks = $request->get(
                'product_racks',
                null
            );

            if (!empty($product_racks)) {
                $this->productUtil->addRackDetails(
                    $business_id,
                    $product->id,
                    $product_racks
                );
            }

            /*
         * Actualiza datos de estanterías.
         */
            $product_racks_update = $request->get(
                'product_racks_update',
                null
            );

            if (!empty($product_racks_update)) {
                $this->productUtil->updateRackDetails(
                    $business_id,
                    $product->id,
                    $product_racks_update
                );
            }

            DB::commit();

            $output = [
                'success' => 1,
                'msg' => __('product.product_updated_success'),
            ];
        } catch (\Exception $e) {
            DB::rollBack();

            Log::emergency(
                'File:' . $e->getFile() .
                    ' Line:' . $e->getLine() .
                    ' Message:' . $e->getMessage()
            );

            $output = [
                'success' => 0,
                'msg' => __('messages.something_went_wrong'),
            ];

            /*
         * Retorna aquí para evitar utilizar $product
         * si ocurrió un error antes de obtenerlo.
         */
            return redirect('products')
                ->with('status', $output);
        }

        /*
     * Redirecciones según el botón utilizado.
     */
        if (
            $request->input('submit_type') ==
            'update_n_edit_opening_stock'
        ) {
            return redirect()->action(
                'OpeningStockController@add',
                ['product_id' => $product->id]
            );
        }

        if (
            $request->input('submit_type') ==
            'submit_n_add_selling_prices'
        ) {
            return redirect()->action(
                'ProductController@addSellingPrices',
                [$product->id]
            );
        }

        if (
            $request->input('submit_type') ==
            'save_n_add_another'
        ) {
            return redirect()
                ->action('ProductController@create')
                ->with('status', $output);
        }

        return redirect('products')
            ->with('status', $output);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Product  $product
     * @return \Illuminate\Http\Response
     */
    public function destroy($id) //Testeado
    {
        if (!auth()->user()->can('product.delete')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');

            $product = Product::where('id', $id)
                ->where('business_id', $business_id)
                ->first();

            if ($product) {
                DB::beginTransaction();

                VariationLocationDetails::where('product_id', $id)->delete();
                Variation::where('product_id', $id)->delete();
                $product->delete();

                DB::commit();
            }

            $output = [
                'success' => true,
                'msg' => __("lang_v1.product_delete_success")
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            Log::emergency("File:" . $e->getFile() . "Line:" . $e->getLine() . "Message:" . $e->getMessage());

            $output = [
                'success' => false,
                'msg' => __("messages.something_went_wrong")
            ];
        }

        return $output;
    }

    /**
     * Get subcategories list for a category.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function getSubCategories(Request $request)
    {
        if (!empty($request->input('cat_id'))) {
            $category_id = $request->input('cat_id');
            $business_id = $request->session()->get('user.business_id');
            $sub_categories = Category::where('business_id', $business_id)
                ->where('parent_id', $category_id)
                ->select(['name', 'id'])
                ->get();
            $html = '<option value="">None</option>';
            if (!empty($sub_categories)) {
                foreach ($sub_categories as $sub_category) {
                    $html .= '<option value="' . $sub_category->id . '">' . $sub_category->name . '</option>';
                }
            }
            echo $html;
            exit;
        }
    }

    /**
     * Get product form parts.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function getProductVariationFormPart(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $business = Business::findorfail($business_id);
        $profit_percent = $business->default_profit_percent;

        $action = $request->input('action');
        if ($request->input('action') == "add") {
            if ($request->input('type') == 'single') {
                return view('product.partials.single_product_form_part')
                    ->with(['profit_percent' => $profit_percent]);
            } elseif ($request->input('type') == 'variable') {
                $variation_templates = VariationTemplate::where('business_id', $business_id)->pluck('name', 'id')->toArray();
                $variation_templates = ["" => __('messages.please_select')] + $variation_templates;

                return view('product.partials.variable_product_form_part')
                    ->with(compact('variation_templates', 'profit_percent', 'action'));
            }
        } elseif ($request->input('action') == "edit" || $request->input('action') == "duplicate") {
            $product_id = $request->input('product_id');

            if ($request->input('type') == 'single') {
                $product_deatails = ProductVariation::where('product_id', $product_id)
                    ->has('variations')
                    ->first();
                //Log::debug($product_deatails);                                    

                return view('product.partials.edit_single_product_form_part')
                    ->with(compact('product_deatails'));
            } elseif ($request->input('type') == 'variable') {
                $product_variations = ProductVariation::where('product_id', $product_id)
                    ->with(['variations'])
                    ->get();

                return view('product.partials.variable_product_form_part')
                    ->with(compact('product_variations', 'profit_percent', 'action'));
            }
        }
    }

    /**
     * Get product form parts.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function getVariationValueRow(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $business = Business::findorfail($business_id);
        $profit_percent = $business->default_profit_percent;

        $variation_index = $request->input('variation_row_index');
        $value_index = $request->input('value_index') + 1;

        $row_type = $request->input('row_type', 'add');

        return view('product.partials.variation_value_row')
            ->with(compact('profit_percent', 'variation_index', 'value_index', 'row_type'));
    }

    /**
     * Get product form parts.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function getProductVariationRow(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $business = Business::findorfail($business_id);
        $profit_percent = $business->default_profit_percent;

        $variation_templates = VariationTemplate::where('business_id', $business_id)
            ->pluck('name', 'id')->toArray();
        $variation_templates = ["" => __('messages.please_select')] + $variation_templates;

        $row_index = $request->input('row_index', 0);
        $action = $request->input('action');

        return view('product.partials.product_variation_row')
            ->with(compact('variation_templates', 'row_index', 'action', 'profit_percent'));
    }

    /**
     * Get product form parts.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function getVariationTemplate(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $business = Business::findorfail($business_id);
        $profit_percent = $business->default_profit_percent;

        $template = VariationTemplate::where('id', $request->input('template_id'))
            ->with(['values'])
            ->first();
        $row_index = $request->input('row_index');

        return view('product.partials.product_variation_template')
            ->with(compact('template', 'row_index', 'profit_percent'));
    }

    /**
     * Retrieves products list.
     *
     * @param  string  $q
     * @param  boolean  $check_qty
     *
     * @return JSON
     */
    public function getProducts() //Testeado
    {
        $term = request()->input('term', '');

        $type = substr($term, 0, 2);
        $peso = 0;

        if ($type == '20') {
            $peso = substr($term, 7, 5);
            $term = substr($term, 0, 7);
        }

        $location_id = request()->input('location_id', '');

        $check_qty = request()->input('check_qty', false);

        $price_group_id = request()->input('price_group', '');

        $business_id = request()->session()->get('user.business_id');

        $products = Product::join('variations', 'products.id', '=', 'variations.product_id')
            ->active()
            ->whereNull('variations.deleted_at')
            ->leftjoin('units as U', 'products.unit_id', '=', 'U.id')
            ->leftjoin(
                'variation_location_details AS VLD',
                function ($join) use ($location_id) {
                    $join->on('variations.id', '=', 'VLD.variation_id');

                    if (!empty($location_id)) {
                        $join->where(function ($query) use ($location_id) {
                            $query->where('VLD.location_id', '=', $location_id);
                            $query->orWhereNull('VLD.location_id');
                        });
                    }
                }
            );
        if (!empty($price_group_id)) {
            $products->leftjoin(
                'variation_group_prices AS VGP',
                function ($join) use ($price_group_id) {
                    $join->on('variations.id', '=', 'VGP.variation_id')
                        ->where('VGP.price_group_id', '=', $price_group_id);
                }
            );
        }
        $products->where('products.business_id', $business_id)
            ->where('products.type', '!=', 'modifier');

        //Include search
        if (!empty($term)) {
            $products->where(function ($query) use ($term) {
                $query->where('products.name', 'like', '%' . $term . '%');
                $query->orWhere('sku', 'like', '%' . $term . '%');
                $query->orWhere('sub_sku', 'like', '%' . $term . '%');
            });
        }

        //Include check for quantity
        if ($check_qty) {
            $products->where('VLD.qty_available', '>', 0);
        }

        $products->select(
            'products.id as product_id',
            'products.name',
            'products.type',
            'products.enable_stock',
            'variations.id as variation_id',
            'variations.name as variation',
            'VLD.qty_available',
            'VLD.location_id',
            'variations.sell_price_inc_tax as selling_price',
            'variations.sub_sku',
            'U.short_name as unit',
            'variations.precioMayorista as precioMayorista',
            'variations.cantidadMayorista as cantidadMayorista',
        );
        if (!empty($price_group_id)) {
            $products->addSelect('VGP.price_inc_tax as variation_group_price');
        }
        $result = $products->distinct()->orderBy('VLD.qty_available', 'desc')
            ->get();


        $array = array($peso, $result);
        return json_encode($result);
    }

    /**
     * Retrieves products list without variation list
     *
     * @param  string  $q
     * @param  boolean  $check_qty
     *
     * @return JSON
     */
    public function getProductsWithoutVariations()
    {
        if (request()->ajax()) {
            $term = request()->input('term', '');
            //$location_id = request()->input('location_id', '');

            //$check_qty = request()->input('check_qty', false);

            $business_id = request()->session()->get('user.business_id');

            $products = Product::join('variations', 'products.id', '=', 'variations.product_id')
                ->where('products.business_id', $business_id)
                ->where('products.type', '!=', 'modifier');

            //Include search
            if (!empty($term)) {
                $products->where(function ($query) use ($term) {
                    $query->where('products.name', 'like', '%' . $term . '%');
                    $query->orWhere('sku', 'like', '%' . $term . '%');
                    $query->orWhere('sub_sku', 'like', '%' . $term . '%');
                });
            }

            //Include check for quantity
            // if($check_qty){
            //     $products->where('VLD.qty_available', '>', 0);
            // }

            $products = $products->groupBy('products.id')
                ->select(
                    'products.id as product_id',
                    'products.name',
                    'products.type',
                    'products.enable_stock',
                    'products.sku'
                )
                ->orderBy('products.name')
                ->get();
            return json_encode($products);
        }
    }

    /**
     * Checks if product sku already exists.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function checkProductSku(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $sku = $request->input('sku');
        $product_id = $request->input('product_id');

        //check in products table
        $query = Product::where('business_id', $business_id)
            ->where('sku', $sku);

        if (!empty($product_id)) {
            $query->where('id', '!=', $product_id);
        }
        $count = $query->count();

        //check in variation table if $count = 0
        if ($count == 0) {
            $count = Variation::where('sub_sku', $sku)
                ->join('products', 'variations.product_id', '=', 'products.id')
                ->where('product_id', '!=', $product_id)
                ->where('business_id', $business_id)
                ->count();
        }
        if ($count == 0) {
            echo "true";
            exit;
        } else {
            echo "false";
            exit;
        }
    }

    /**
     * Loads quick add product modal.
     *
     * @return \Illuminate\Http\Response
     */
    public function quickAdd()
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        $product_name = !empty(request()->input('product_name')) ? request()->input('product_name') : '';

        $product_for = !empty(request()->input('product_for')) ? request()->input('product_for') : null;


        $business_id = request()->session()->get('user.business_id');
        $categories = Category::where('business_id', $business_id)
            ->where('parent_id', 0)
            ->pluck('name', 'id');
        $brands = Brands::where('business_id', $business_id)
            ->pluck('name', 'id');
        $units = Unit::where('business_id', $business_id)
            ->pluck('short_name', 'id');

        $tax_dropdown = TaxRate::forBusinessDropdown($business_id, true, true);
        $taxes = $tax_dropdown['tax_rates'];
        $tax_attributes = $tax_dropdown['attributes'];

        $barcode_types = $this->barcode_types;

        $default_profit_percent = Business::where('id', $business_id)->value('default_profit_percent');

        $locations = BusinessLocation::forDropdown($business_id);

        $enable_expiry = request()->session()->get('business.enable_product_expiry');
        $enable_lot = request()->session()->get('business.enable_lot_number');

        $module_form_parts = $this->moduleUtil->getModuleData('product_form_part');

        return view('product.partials.quick_add_product')
            ->with(compact('categories', 'brands', 'units', 'taxes', 'barcode_types', 'default_profit_percent', 'tax_attributes', 'product_name', 'locations', 'product_for', 'enable_expiry', 'enable_lot', 'module_form_parts'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function saveQuickProduct(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request
                ->session()
                ->get('user.business_id');

            $form_fields = [
                'name',
                'brand_id',
                'unit_id',
                'category_id',
                'tax',
                'type',
                'barcode_type',
                'sku',
                'alert_quantity',
                'tax_type',

                'weight',
                'length',
                'measurement_type',
                'manages_packages',

                'product_description',
                'hasMayorista',
            ];

            /*
         * Campos agregados por módulos.
         * Debe utilizar el mismo método que store().
         */
            $module_form_fields = $this->moduleUtil
                ->getModuleFormField('product_form_fields');

            if (!empty($module_form_fields)) {
                $form_fields = array_merge(
                    $form_fields,
                    $module_form_fields
                );
            }

            $product_details = $request->only($form_fields);

            /*
         * Datos generales.
         */
            $product_details['type'] = !empty($product_details['type'])
                ? $product_details['type']
                : 'single';

            $product_details['business_id'] = $business_id;

            $product_details['created_by'] = $request
                ->session()
                ->get('user.id');

            $product_details['product_description'] =
                $request->input('product_description');

            /*
         * Manejo de stock.
         */
            $product_details['enable_stock'] =
                (int) $request->input('enable_stock', 0) === 1
                ? 1
                : 0;

            $product_details['alert_quantity'] =
                !empty($product_details['alert_quantity'])
                ? $this->productUtil->num_uf(
                    $product_details['alert_quantity']
                )
                : 0;

            /*
         * Precio mayorista.
         */
            $product_details['hasMayorista'] =
                (int) $request->input('hasMayorista', 0) === 1
                ? 1
                : 0;

            /*
         * Manejo por piezas.
         */
            $product_details['manages_packages'] =
                (int) $request->input('manages_packages', 0) === 1
                ? 1
                : 0;

            /*
         * Tipo de medida.
         */
            $measurement_type = $request->input(
                'measurement_type',
                'linear'
            );

            if (
                !in_array(
                    $measurement_type,
                    ['linear', 'surface'],
                    true
                )
            ) {
                $measurement_type = 'linear';
            }

            $product_details['measurement_type'] =
                $measurement_type;

            /*
         * Peso y largo/superficie.
         */
            $product_details['weight'] = null;
            $product_details['length'] = null;

            if ($product_details['manages_packages'] === 1) {
                $weight = $this->productUtil->num_uf(
                    $request->input('weight')
                );

                $length = $this->productUtil->num_uf(
                    $request->input('length')
                );

                if ($weight <= 0) {
                    return response()->json([
                        'success' => 0,
                        'msg' => 'Debes ingresar el peso por unidad de medida.',
                    ], 422);
                }

                if ($length <= 0) {
                    return response()->json([
                        'success' => 0,
                        'msg' => 'Debes ingresar el largo o la superficie de la pieza.',
                    ], 422);
                }

                $product_details['weight'] = $weight;
                $product_details['length'] = $length;
            }

            /*
         * Subcategoría, si posteriormente se agrega al modal.
         */
            if (!empty($request->input('sub_category_id'))) {
                $product_details['sub_category_id'] =
                    $request->input('sub_category_id');
            }

            /*
         * IMEI o número de serie.
         */
            $product_details['enable_sr_no'] =
                (int) $request->input('enable_sr_no', 0) === 1
                ? 1
                : 0;

            /*
         * Vencimiento.
         */
            $expiry_enabled = $request
                ->session()
                ->get('business.enable_product_expiry');

            if (
                !empty($request->input('expiry_period_type')) &&
                !empty($request->input('expiry_period')) &&
                !empty($expiry_enabled) &&
                $product_details['enable_stock'] === 1
            ) {
                $product_details['expiry_period_type'] =
                    $request->input('expiry_period_type');

                $product_details['expiry_period'] =
                    $this->productUtil->num_uf(
                        $request->input('expiry_period')
                    );
            }

            /*
         * SKU temporal.
         */
            if (empty($product_details['sku'])) {
                $product_details['sku'] = ' ';
            }

            /*
         * Validación del precio en dólares antes de abrir
         * la transacción.
         */
            $purchase_price_in_usd =
                (int) $request->input(
                    'purchase_price_in_usd',
                    0
                ) === 1;

            $default_purchase_price_usd = null;

            if ($purchase_price_in_usd) {
                $default_purchase_price_usd =
                    $this->productUtil->num_uf(
                        $request->input('single_dpp_usd')
                    );

                if ($default_purchase_price_usd <= 0) {
                    return response()->json([
                        'success' => 0,
                        'msg' => 'El precio de compra en dólares debe ser mayor que cero.',
                    ], 422);
                }
            }

            DB::beginTransaction();

            /*
         * Crear producto.
         */
            $product = Product::create($product_details);

            /*
         * Generar SKU automático.
         */
            if (empty(trim($request->input('sku')))) {
                $product->sku = $this->productUtil
                    ->generateProductSku($product->id);

                $product->save();
            }

            /*
         * Crear la variación exactamente como en store().
         */
            $this->productUtil->createSingleProductVariation(
                $product->id,
                $product->sku,
                $request->input('single_dpp'),
                $request->input('single_dpp_inc_tax'),
                $request->input('profit_percent'),
                $request->input('single_dsp'),
                $request->input('single_dsp_inc_tax'),
                $request->input('precioMayorista'),
                $request->input('cantidadMayorista')
            );

            /*
         * Guardar precio base USD en la variación.
         */
            $variation = Variation::where(
                'product_id',
                $product->id
            )
                ->whereNull('deleted_at')
                ->firstOrFail();

            $variation->default_purchase_price_usd =
                $purchase_price_in_usd
                ? $default_purchase_price_usd
                : null;

            $variation->save();

            /*
         * Agregar stock inicial.
         *
         * La quantity ya llega calculada en kilos desde
         * el JavaScript del modal.
         */
            if (
                $product->enable_stock === 1 &&
                !empty($request->input('opening_stock'))
            ) {
                $user_id = $request
                    ->session()
                    ->get('user.id');

                $transaction_date = $request
                    ->session()
                    ->get('financial_year.start');

                $transaction_date = Carbon::createFromFormat(
                    'Y-m-d',
                    $transaction_date
                )->toDateTimeString();

                $this->productUtil->addSingleProductOpeningStock(
                    $business_id,
                    $product,
                    $request->input('opening_stock'),
                    $transaction_date,
                    $user_id
                );
            }

            DB::commit();

            /*
         * Recarga relaciones para devolver al POS
         * la variación recién creada.
         */
            $product->load('variations');

            return response()->json([
                'success' => 1,
                'msg' => __('product.product_added_success'),
                'product' => $product,
                'variation' => $product->variations->first(),
            ]);
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            Log::emergency(
                'File:' . $e->getFile() .
                    ' Line:' . $e->getLine() .
                    ' Message:' . $e->getMessage()
            );

            return response()->json([
                'success' => 0,
                'msg' => __('messages.something_went_wrong'),
            ], 500);
        }
    }
    /**
     * Display the specified resource.
     *
     * @param  \App\Product  $product
     * @return \Illuminate\Http\Response
     */
    public function view($id)
    {
        if (!auth()->user()->can('product.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        $product = Product::where('business_id', $business_id)
            ->where('id', $id)
            ->with(['brand', 'unit', 'category', 'sub_category', 'product_tax', 'variations', 'variations.product_variation', 'variations.group_prices'])
            ->first();

        $price_groups = SellingPriceGroup::where('business_id', $business_id)->pluck('name', 'id');

        $allowed_group_prices = [];
        foreach ($price_groups as $key => $value) {
            if (auth()->user()->can('selling_price_group.' . $key)) {
                $allowed_group_prices[$key] = $value;
            }
        }

        $group_price_details = [];

        foreach ($product->variations as $variation) {
            foreach ($variation->group_prices as $group_price) {
                $group_price_details[$variation->id][$group_price->price_group_id] = $group_price->price_inc_tax;
            }
        }

        $rack_details = $this->productUtil->getRackDetails($business_id, $id, true);

        return view('product.view-modal')->with(compact(
            'product',
            'rack_details',
            'allowed_group_prices',
            'group_price_details'
        ));
    }

    /**
     * Mass deletes products.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function massDestroy(Request $request) //Testeado
    {
        if (!auth()->user()->can('product.delete')) {
            abort(403, 'Unauthorized action.');
        }
        try {
            if (!empty($request->input('selected_rows'))) {
                $business_id = $request->session()->get('user.business_id');
                $selected_rows = explode(',', $request->input('selected_rows'));

                $products = Product::where('business_id', $business_id)
                    ->whereIn('id', $selected_rows)
                    ->with('purchase_lines')
                    ->get();

                DB::beginTransaction();

                foreach ($products as $product) {
                    VariationLocationDetails::where('product_id', $product->id)->delete();
                    $product->delete();
                }

                DB::commit();
            }

            $output = [
                'success' => 0,
                'msg' => __('lang_v1.products_could_not_be_deleted')
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            Log::emergency("File:" . $e->getFile() . "Line:" . $e->getLine() . "Message:" . $e->getMessage());

            $output = [
                'success' => 0,
                'msg' => __("messages.something_went_wrong")
            ];
        }

        return redirect()->back()->with(['status' => $output]);
    }

    /**
     * Shows form to add selling price group prices for a product.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function addSellingPrices($id)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $product = Product::where('business_id', $business_id)
            ->with(['variations', 'variations.group_prices', 'variations.product_variation'])
            ->findOrFail($id);

        $price_groups = SellingPriceGroup::where('business_id', $business_id)
            ->get();
        $variation_prices = [];
        foreach ($product->variations as $variation) {
            foreach ($variation->group_prices as $group_price) {
                $variation_prices[$variation->id][$group_price->price_group_id] = $group_price->price_inc_tax;
            }
        }
        return view('product.add-selling-prices')->with(compact('product', 'price_groups', 'variation_prices'));
    }

    /**
     * Saves selling price group prices for a product.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function saveSellingPrices(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request->session()->get('user.business_id');
            $product = Product::where('business_id', $business_id)
                ->with(['variations'])
                ->findOrFail($request->input('product_id'));
            DB::beginTransaction();
            foreach ($product->variations as $variation) {
                $variation_group_prices = [];
                foreach ($request->input('group_prices') as $key => $value) {
                    if (isset($value[$variation->id])) {
                        $variation_group_price =
                            VariationGroupPrice::where('variation_id', $variation->id)
                            ->where('price_group_id', $key)
                            ->first();
                        if (empty($variation_group_price)) {
                            $variation_group_price = new VariationGroupPrice([
                                'variation_id' => $variation->id,
                                'price_group_id' => $key
                            ]);
                        }

                        $variation_group_price->price_inc_tax = $this->productUtil->num_uf($value[$variation->id]);
                        $variation_group_prices[] = $variation_group_price;
                    }
                }

                if (!empty($variation_group_prices)) {
                    $variation->group_prices()->saveMany($variation_group_prices);
                }
            }
            DB::commit();
            $output = [
                'success' => 1,
                'msg' => __("lang_v1.updated_success")
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            Log::emergency("File:" . $e->getFile() . "Line:" . $e->getLine() . "Message:" . $e->getMessage());

            $output = [
                'success' => 0,
                'msg' => __("messages.something_went_wrong")
            ];
        }

        if ($request->input('submit_type') == 'submit_n_add_opening_stock') {
            return redirect()->action(
                'OpeningStockController@add',
                ['product_id' => $product->id]
            );
        } elseif ($request->input('submit_type') == 'save_n_add_another') {
            return redirect()->action(
                'ProductController@create'
            )->with('status', $output);
        }

        return redirect('products')->with('status', $output);
    }

    public function viewGroupPrice($id)
    {
        if (!auth()->user()->can('product.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        $product = Product::where('business_id', $business_id)
            ->where('id', $id)
            ->with(['variations', 'variations.product_variation', 'variations.group_prices'])
            ->first();

        $price_groups = SellingPriceGroup::where('business_id', $business_id)->pluck('name', 'id');

        $allowed_group_prices = [];
        foreach ($price_groups as $key => $value) {
            if (auth()->user()->can('selling_price_group.' . $key)) {
                $allowed_group_prices[$key] = $value;
            }
        }

        $group_price_details = [];

        foreach ($product->variations as $variation) {
            foreach ($variation->group_prices as $group_price) {
                $group_price_details[$variation->id][$group_price->price_group_id] = $group_price->price_inc_tax;
            }
        }

        return view('product.view-product-group-prices')->with(compact('product', 'allowed_group_prices', 'group_price_details'));
    }

    /**
     * Mass deactivates products.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function massDeactivate(Request $request) //Testeado
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }
        try {
            if (!empty($request->input('selected_products'))) {
                $business_id = $request->session()->get('user.business_id');

                $selected_products = explode(',', $request->input('selected_products'));

                DB::beginTransaction();

                Product::where('business_id', $business_id)
                    ->whereIn('id', $selected_products)
                    ->update(['is_inactive' => 1]);

                DB::commit();
            }

            $output = [
                'success' => 1,
                'msg' => __('lang_v1.products_deactivated_success')
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            Log::emergency("File:" . $e->getFile() . "Line:" . $e->getLine() . "Message:" . $e->getMessage());

            $output = [
                'success' => 0,
                'msg' => __("messages.something_went_wrong")
            ];
        }

        return redirect()->back()->with(['status' => $output]);
    }

    /**
     * Activates the specified resource from storage.
     *
     * @param  \App\Product  $product
     * @return \Illuminate\Http\Response
     */
    public function activate($id) //Testeado
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');
            Product::where('id', $id)
                ->where('business_id', $business_id)
                ->update(['is_inactive' => 0]);

            $output = [
                'success' => true,
                'msg' => __("lang_v1.updated_success")
            ];
        } catch (\Exception $e) {
            Log::emergency("File:" . $e->getFile() . "Line:" . $e->getLine() . "Message:" . $e->getMessage());

            $output = [
                'success' => false,
                'msg' => __("messages.something_went_wrong")
            ];
        }

        return $output;
    }


    public function selectionUpdate(Request $request)
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $request->session()->get('user.business_id');

        $request->validate([
            'products-ids' => 'required|json',
            'typeOfUpdate' => 'required|in:percentage,fixed',
            'increment-percent' => 'required_if:typeOfUpdate,percentage|nullable|numeric|gt:-100',
            'fixed-value' => 'required_if:typeOfUpdate,fixed|nullable|numeric|min:0',
        ]);

        $ids = json_decode($request->input('products-ids'), true);

        if (!is_array($ids) || empty($ids)) {
            return redirect('products')->with('status', [
                'success' => 0,
                'msg' => 'No se seleccionaron productos.',
            ]);
        }

        $type = $request->input('typeOfUpdate');

        $increment = $type === 'percentage'
            ? (float) $request->input('increment-percent')
            : (float) $request->input('fixed-value');

        try {

            DB::transaction(function () use (
                $business_id,
                $ids,
                $type,
                $increment
            ) {

                $variations = Variation::with(['product.product_tax'])
                    ->whereHas('product', function ($query) use (
                        $business_id,
                        $ids
                    ) {
                        $query->where('business_id', $business_id)
                            ->whereIn('id', $ids);
                    })
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->get();

                foreach ($variations as $variation) {

                    $product = $variation->product;

                    $tax_rate = (float) (
                        optional($product->product_tax)->amount ?? 0
                    );

                    $tax_multiplier = 1 + ($tax_rate / 100);

                    /*
                 * PRODUCTOS CON COSTO EN DOLARES
                 */
                    if (
                        $variation->default_purchase_price_usd !== null &&
                        (float) $variation->default_purchase_price_usd > 0
                    ) {

                        $old_usd_cost = (float)
                        $variation->default_purchase_price_usd;

                        $old_peso_cost = (float)
                        $variation->default_purchase_price;

                        if ($old_peso_cost <= 0) {
                            throw new \RuntimeException(
                                'El producto ' . $product->name .
                                    ' tiene costo USD pero no tiene costo en pesos válido.'
                            );
                        }

                        /*
                     * Conservamos la cotización utilizada
                     * actualmente por el producto.
                     */
                        $exchange_rate = $old_peso_cost / $old_usd_cost;

                        if ($type === 'percentage') {

                            $new_usd_cost = $old_usd_cost *
                                (1 + $increment / 100);
                        } else {

                            $new_usd_cost = $old_usd_cost + $increment;
                        }

                        $new_usd_cost = round($new_usd_cost, 4);

                        if ($new_usd_cost <= 0) {
                            throw new \RuntimeException(
                                'El nuevo costo USD debe ser mayor que cero.'
                            );
                        }

                        $new_peso_cost = round(
                            $new_usd_cost * $exchange_rate,
                            4
                        );

                        $profit_percent = (float)
                        $variation->profit_percent;

                        $new_sell_price = round(
                            $new_peso_cost *
                                (1 + $profit_percent / 100),
                            4
                        );

                        $variation->default_purchase_price_usd =
                            $new_usd_cost;

                        $variation->default_purchase_price =
                            $new_peso_cost;

                        $variation->dpp_inc_tax = round(
                            $new_peso_cost * $tax_multiplier,
                            4
                        );

                        $variation->default_sell_price =
                            $new_sell_price;

                        $variation->sell_price_inc_tax = round(
                            $new_sell_price * $tax_multiplier,
                            4
                        );
                    } else {

                        /*
                     * PRODUCTOS TRADICIONALES EN PESOS
                     */

                        $old_final_price = (float)
                        $variation->sell_price_inc_tax;

                        if ($type === 'percentage') {

                            $new_final_price = $old_final_price *
                                (1 + $increment / 100);
                        } else {

                            $new_final_price = $old_final_price +
                                $increment;
                        }

                        $variation->sell_price_inc_tax = round(
                            $new_final_price,
                            4
                        );

                        $variation->default_sell_price = round(
                            $new_final_price / $tax_multiplier,
                            4
                        );
                    }

                    /*
                 * Detectar si se modificó el precio base USD.
                 */
                    $usdChanged = $variation->isDirty(
                        'default_purchase_price_usd'
                    );

                    $variation->save();

                    /*
                 * Actualizar referencias USD de las
                 * ventas pendientes de cobro.
                 */
                    if ($usdChanged) {

                        $this->updateDueSalesUsdPrice(
                            $business_id,
                            $variation
                        );
                    }
                }
            });

            $output = [
                'success' => 1,
                'msg' => 'Precios actualizados con éxito.',
            ];
        } catch (\Exception $e) {

            Log::emergency(
                'Error en selectionUpdate. File:' .
                    $e->getFile() .
                    ' Line:' . $e->getLine() .
                    ' Message:' . $e->getMessage()
            );

            $output = [
                'success' => 0,
                'msg' => $e->getMessage(),
            ];
        }

        return redirect('products')->with('status', $output);
    }
    /**
     * Function to display view for massive price update
     */
    public function massiveUpdate()
    {
        $products = Product::all();
        $business_id = request()->session()->get('user.business_id');
        $categories = Category::where('business_id', $business_id)
            ->where('parent_id', 0)
            ->pluck('name', 'id');
        $brands = Brands::where('business_id', $business_id)
            ->pluck('name', 'id');
        return view('product.view-massive')->with(compact('products', 'brands', 'categories', 'business_id'));
    }

    /**
     * Function to update sell price massively
     */

    public function massiveUpdatePercent(Request $request)
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }

        $request->validate([
            'increment-percent' => 'required|numeric|gt:-100',
            'brand_id' => 'nullable|integer',
            'category_id' => 'nullable|integer',
            'sub_category_id' => 'nullable|integer',
        ]);

        $business_id = $request->session()->get('user.business_id');

        $filters = $request->only([
            'brand_id',
            'category_id',
            'sub_category_id',
        ]);

        $increment = (float) $request->input('increment-percent');

        $multiplier = 1 + ($increment / 100);

        try {

            $updated_usd = 0;
            $updated_pesos = 0;

            DB::transaction(function () use (
                $business_id,
                $filters,
                $multiplier,
                &$updated_usd,
                &$updated_pesos
            ) {

                $variations = Variation::with(['product.product_tax'])
                    ->whereHas('product', function ($query) use (
                        $business_id,
                        $filters
                    ) {

                        $query->where('business_id', $business_id);

                        if (!empty($filters['brand_id'])) {
                            $query->where(
                                'brand_id',
                                $filters['brand_id']
                            );
                        }

                        if (!empty($filters['category_id'])) {
                            $query->where(
                                'category_id',
                                $filters['category_id']
                            );
                        }

                        if (!empty($filters['sub_category_id'])) {
                            $query->where(
                                'sub_category_id',
                                $filters['sub_category_id']
                            );
                        }
                    })
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->get();

                foreach ($variations as $variation) {

                    $product = $variation->product;

                    $tax_rate = (float) (
                        optional($product->product_tax)->amount ?? 0
                    );

                    $tax_multiplier = 1 + ($tax_rate / 100);

                    /*
                 * PRODUCTOS CON COSTO EN DOLARES
                 */
                    if (
                        $variation->default_purchase_price_usd !== null &&
                        (float) $variation->default_purchase_price_usd > 0
                    ) {

                        $old_usd_cost = (float)
                        $variation->default_purchase_price_usd;

                        $old_peso_cost = (float)
                        $variation->default_purchase_price;

                        if ($old_peso_cost <= 0) {

                            throw new \RuntimeException(
                                'El producto ' . $product->name .
                                    ' tiene costo USD pero no tiene ' .
                                    'un costo en pesos valido.'
                            );
                        }

                        /*
                     * Conservamos la cotización actual
                     * utilizada por el producto.
                     */
                        $exchange_rate = $old_peso_cost / $old_usd_cost;

                        /*
                     * Nuevo costo base en dólares.
                     */
                        $new_usd_cost = round(
                            $old_usd_cost * $multiplier,
                            4
                        );

                        if ($new_usd_cost <= 0) {
                            throw new \RuntimeException(
                                'El nuevo costo USD debe ser mayor que cero.'
                            );
                        }

                        /*
                     * Recalculamos el costo en pesos.
                     */
                        $new_peso_cost = round(
                            $new_usd_cost * $exchange_rate,
                            4
                        );

                        /*
                     * Conservamos el margen de ganancia.
                     */
                        $profit_percent = (float)
                        $variation->profit_percent;

                        $new_sell_price = round(
                            $new_peso_cost *
                                (1 + $profit_percent / 100),
                            4
                        );

                        /*
                     * Guardamos los nuevos precios.
                     */
                        $variation->default_purchase_price_usd =
                            $new_usd_cost;

                        $variation->default_purchase_price =
                            $new_peso_cost;

                        $variation->dpp_inc_tax = round(
                            $new_peso_cost * $tax_multiplier,
                            4
                        );

                        $variation->default_sell_price =
                            $new_sell_price;

                        $variation->sell_price_inc_tax = round(
                            $new_sell_price * $tax_multiplier,
                            4
                        );

                        $updated_usd++;
                    } else {

                        /*
                     * PRODUCTOS TRADICIONALES EN PESOS
                     */

                        $variation->default_sell_price = round(
                            (float) $variation->default_sell_price *
                                $multiplier,
                            4
                        );

                        $variation->sell_price_inc_tax = round(
                            (float) $variation->sell_price_inc_tax *
                                $multiplier,
                            4
                        );

                        $updated_pesos++;
                    }

                    /*
                 * Detectar cambios en el precio base USD.
                 */
                    $usdChanged = $variation->isDirty(
                        'default_purchase_price_usd'
                    );

                    $variation->save();

                    /*
                 * Actualizar referencias USD de las
                 * ventas pendientes de cobro.
                 */
                    if ($usdChanged) {

                        $this->updateDueSalesUsdPrice(
                            $business_id,
                            $variation
                        );
                    }
                }
            });

            $output = [
                'success' => 1,
                'msg' => 'Precios actualizados correctamente. ' .
                    'Productos USD: ' . $updated_usd .
                    ' | Productos en pesos: ' . $updated_pesos,
            ];
        } catch (\Exception $e) {

            Log::emergency(
                'Error massiveUpdatePercent. File: ' .
                    $e->getFile() .
                    ' Line: ' . $e->getLine() .
                    ' Message: ' . $e->getMessage()
            );

            $output = [
                'success' => 0,
                'msg' => $e->getMessage() .
                    ' en la linea ' . $e->getLine(),
            ];
        }

        return redirect('products')->with('status', $output);
    }
    private function updateDueSalesUsdPrice($business_id, $variation)
    {
        $usd = (float) $variation->default_purchase_price_usd;

        // No modificar productos no dolarizados.
        if ($usd <= 0) {
            return;
        }

        $business = Business::findOrFail($business_id);

        $exchangeRate = (float) $business->usd_exchange_rate;

        if ($exchangeRate <= 0) {
            throw new \RuntimeException(
                'La cotización del dólar no es válida.'
            );
        }

        $margen = (float) $variation->profit_percent;

        // Precio unitario neto en pesos.
        $precioNeto = round(
            $usd * $exchangeRate * (1 + $margen / 100),
            2
        );

        // Buscar líneas pendientes del producto actualizado.
        $lines = DB::table('transaction_sell_lines as tsl')
            ->join(
                'transactions as t',
                't.id',
                '=',
                'tsl.transaction_id'
            )
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->whereIn('t.payment_status', ['due', 'partial'])
            ->where(function ($query) {
                $query->whereNull('t.cae')
                    ->orWhere('t.cae', '');
            })
            ->where('tsl.variation_id', $variation->id)
            ->whereNull('tsl.parent_sell_line_id')
            ->where('tsl.unit_price_usd', '>', 0)
            ->select('tsl.*')
            ->lockForUpdate()
            ->get();

        $transactionIds = [];

        foreach ($lines as $line) {

            $coeficiente = 1;

            if ($line->tax_id == 1) {
                $coeficiente = 1.21;
            } elseif ($line->tax_id == 2) {
                $coeficiente = 1.105;
            } elseif ($line->tax_id == 3) {
                $coeficiente = 1.27;
            }

            $precioFinal = round(
                $precioNeto * $coeficiente,
                2
            );

            $itemTax = round(
                $precioFinal - $precioNeto,
                2
            );

            DB::table('transaction_sell_lines')
                ->where('id', $line->id)
                ->update([
                    'unit_price_usd' => $usd,

                    'line_total_usd' => round(
                        $usd * (float) $line->quantity,
                        8
                    ),

                    'unit_price_before_discount' => $precioFinal,
                    'unit_price' => $precioNeto,
                    'unit_price_inc_tax' => $precioFinal,
                    'item_tax' => $itemTax,
                    'updated_at' => now(),
                ]);

            $transactionIds[] = $line->transaction_id;
        }

        /*
     * Recalcular los totales de las ventas afectadas.
     */
        $transactionIds = array_unique($transactionIds);

        foreach ($transactionIds as $transactionId) {

            $transaction = DB::table('transactions')
                ->where('id', $transactionId)
                ->where('business_id', $business_id)
                ->lockForUpdate()
                ->first();

            /*
         * Evitar recalcular incorrectamente ventas con
         * descuentos generales o devoluciones.
         */
            $sellLines = DB::table('transaction_sell_lines')
                ->where('transaction_id', $transactionId)
                ->whereNull('parent_sell_line_id')
                ->get();

            if (
                (float) $transaction->discount_amount != 0 ||
                (float) $transaction->shipping_charges != 0
            ) {
                throw new \RuntimeException(
                    'La venta ' . $transaction->invoice_no .
                        ' tiene descuentos o cargos adicionales.'
                );
            }

            $totalFinal = 0;
            $iva21 = 0;
            $iva10 = 0;
            $iva27 = 0;

            foreach ($sellLines as $sellLine) {

                if (
                    (float) $sellLine->quantity_returned != 0 ||
                    (float) $sellLine->line_discount_amount != 0
                ) {
                    throw new \RuntimeException(
                        'La venta ' . $transaction->invoice_no .
                            ' tiene devoluciones o descuentos por línea.'
                    );
                }

                $cantidad = (float) $sellLine->quantity;

                $subtotalFinal = round(
                    (float) $sellLine->unit_price_inc_tax *
                        $cantidad,
                    2
                );

                $subtotalNeto = round(
                    (float) $sellLine->unit_price *
                        $cantidad,
                    2
                );

                $totalFinal += $subtotalFinal;

                if ($sellLine->tax_id == 1) {
                    $iva21 += $subtotalNeto;
                } elseif ($sellLine->tax_id == 2) {
                    $iva10 += $subtotalNeto;
                } elseif ($sellLine->tax_id == 3) {
                    $iva27 += $subtotalNeto;
                }
            }

            DB::table('transactions')
                ->where('id', $transactionId)
                ->update([
                    'final_total' => round($totalFinal, 2),
                    'total_before_tax' => round($totalFinal, 2),
                    'iva21' => round($iva21, 2),
                    'iva10' => round($iva10, 2),
                    'iva27' => round($iva27, 2),
                    'updated_at' => now(),
                ]);
        }
    }
}
