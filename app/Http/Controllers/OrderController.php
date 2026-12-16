<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Order;
use App\OrderDetail;
use App\Seller;
use App\Product;
use App\Condition;
use App\Company;
use App\Original;
use App\PickingDetail;
use App\Exports\ProductsExport;
use Maatwebsite\Excel\Facades\Excel;

class OrderController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $filter = (object) request()->all();
        if( !isset($filter->sn) ) {
            $filter->sn = '';
            $filter->seller_id = '';
            $filter->company_id = '';
            $filter->txtCompany = '';
            $filter->por_abrobar = '';
            $filter->status = '';
        }
        if (isset($filter->por_aprobar)) {
            // 1. Obtener todos los CFNUMPED con estado EMITIDO desde SQL Server (puede ser Eloquent o query builder)
            $emitidos = \DB::connection('sqlsrv')
                ->table('PEDCAB')
                ->where('CFCOTIZA', 'EMITIDO')
                ->pluck('CFNUMPED');

            // 2. Filtrar con los que tienen activated_at no null en la tabla originals (conexión por defecto)
            $filtrados = Original::whereNotNull('activated_at')
                ->whereIn('CFNUMPED', $emitidos)
                ->pluck('CFNUMPED');
            $models = Order::with('seller', 'company', 'original')->whereIn('CFNUMPED', $filtrados)->paginate(100);
        } else {
            if (isset($filter->txtCompany) && trim($filter->txtCompany) == '') {
                $filter->company_id = '';
            }

            $q = Order::with('seller', 'company', 'original');
            if (\Auth::user()->role_id == 2) {
                $q->where('CFVENDE', \Auth::user()->seller_code);
            }
            if ($filter->sn > 0) {
                $models = $q->where('CFNUMPED', str_pad($filter->sn, 7, "0", STR_PAD_LEFT))->orderBy('CFNUMPED', 'desc')->paginate(100);
            } else {
                if(isset($filter->seller_id) && $filter->seller_id != '') {
                    $q->where('CFVENDE', $filter->seller_id);
                }
                if(isset($filter->company_id) && $filter->company_id != '') {
                    $q->where('CFCODCLI', $filter->company_id);
                }
                if(isset($filter->status) && $filter->status != '') {
                    $q->where('CFCOTIZA', $filter->status);
                }
                $models = $q->orderBy('CFNUMPED', 'desc')->paginate(100);
            }

        }
        if (\Auth::user()->role_id == 2) {
            $sellers = Seller::where('COD_VEN', \Auth::user()->seller_code)->pluck('DES_VEN', 'COD_VEN')->toArray();
        } else {
            $sellers = ['' => 'Seleccionar'] + Seller::all()->pluck('DES_VEN', 'COD_VEN')->toArray();
        }
        
            // $sellers = Seller::all()->pluck('DES_VEN', 'COD_VEN')->toArray();
        return view('partials.filter',compact('models', 'filter', 'sellers'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        $cambio = \DB::connection('starsoft2')->table('TIPO_CAMBIO_SUNAT')->where('VENTA', '>', 0)->orderBy('FECHA', 'desc')->first();
        $conditions = Condition::all()->pluck('DES_FP', 'COD_FP')->toArray();
        if (\Auth::user()->role_id == 2) {
            $sellers = Seller::where('COD_VEN', \Auth::user()->seller_code)->pluck('DES_VEN', 'COD_VEN')->toArray();
        } else {
            $sellers = ['' => 'Seleccionar'] + Seller::all()->pluck('DES_VEN', 'COD_VEN')->toArray();
        }
        $bloquea_original = false;
        $graba_original = true;
        $action = 'create';
        return view('partials.create', compact('conditions', 'sellers', 'cambio', 'bloquea_original', 'graba_original', 'action'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $data = request()->all();
        $last_ot = Order::orderBy('CFNUMPED', 'desc')->first();
        $data['CFNUMPED'] = str_pad(($last_ot->CFNUMPED + 1), 7, "0", STR_PAD_LEFT);
        $data['TIPO'] = 'PD';
        $data['CFFECDOC'] = date('Y-d-m H:i:s');
        $data['CFFECVEN'] = date('Y-d-m H:i:s');
        $data = $this->prepareData($data);
        $model = Order::create($data);
        // Graba el pedido original
        $this->saveOriginal($data);

        if (isset($data['details'])) {
            foreach ($data['details'] as $key => $detail) {
                OrderDetail::create($detail);
            }
        }

        return redirect()->route( 'orders.edit' , $data['CFNUMPED']);
        
        if (isset($data['last_page']) && $data['last_page'] != '') {
            return redirect()->to($data['last_page']);
        }
        return redirect()->route('orders.index');
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        $model = Order::findOrFail($id);
        $conditions = Condition::all()->pluck('DES_FP', 'COD_FP')->toArray();
        if (\Auth::user()->role_id == 2) {
            $sellers = Seller::where('COD_VEN', \Auth::user()->seller_code)->pluck('DES_VEN', 'COD_VEN')->toArray();
        } else {
            $sellers = ['' => 'Seleccionar'] + Seller::all()->pluck('DES_VEN', 'COD_VEN')->toArray();
        }
        // $sellers = Seller::all()->pluck('DES_VEN', 'COD_VEN')->toArray();
        $action = 'show';
        return view('partials.show', compact('model', 'conditions', 'sellers', 'action'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        $model = Order::findOrFail($id);
        // ATENDIDO / PARCIAL / ANULADO / RECHAZADO solo son de lectura
        if (!in_array($model->CFCOTIZA, ['EMITIDO', 'AUTORIZADO'])) {
            return redirect()->route('orders.show', $model->CFNUMPED);
        }
        $conditions = Condition::all()->pluck('DES_FP', 'COD_FP')->toArray();
        if (\Auth::user()->role_id == 2) {
            $sellers = Seller::where('COD_VEN', \Auth::user()->seller_code)->pluck('DES_VEN', 'COD_VEN')->toArray();
        } else {
            $sellers = ['' => 'Seleccionar'] + Seller::all()->pluck('DES_VEN', 'COD_VEN')->toArray();
        }
        // $sellers = Seller::all()->pluck('DES_VEN', 'COD_VEN')->toArray();

        if ($model->CFCOTIZA == 'EMITIDO') {
            $bloquea_original = false;
            if (isset($model->original) and ($model->original->read_only or $model->original->activated_at)) { // esta readonly o bloqueado
                $graba_original = false;
            } else {
                $graba_original = true;
            }
        } else {
            $bloquea_original = true;
            $graba_original = false;
        }

        $action = 'edit';
        // Solo mostrar información de stock/compras cuando el pedido está AUTORIZADO
        $viewData = compact('model', 'conditions', 'sellers', 'bloquea_original', 'graba_original', 'action');
        if ($model->CFCOTIZA == 'AUTORIZADO') {
            $viewData['stockInfo'] = $this->getStockComprasInfo($model);
        }
        return view('partials.edit', $viewData);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        // El estado se valida contra la base de datos: ATENDIDO / PARCIAL / ANULADO / RECHAZADO solo son de lectura
        $order = Order::find($id);
        if ($order && !in_array($order->CFCOTIZA, ['EMITIDO', 'AUTORIZADO'])) {
            if (request()->ajax()) {
                return response()->json([
                    'id' => $id,
                    'message' => 'El pedido está ' . $order->CFCOTIZA . ' y ya no se puede editar.',
                ], 403);
            }
            return redirect()->route('orders.show', $id);
        }
        $data = request()->all();
        $data['CFNUMPED'] = $id;
        $status_before = $data['CFCOTIZA'];
        $data = $this->prepareData($data);
        $data['CFCOTIZA'] = $status_before;
        Order::updateOrCreate(['CFNUMPED' => $id], $data);
        // Graba el pedido original
        if ($data['graba_original']) {
            $this->saveOriginal($data);
        }
        if ($data['bloquea_original']) {
            Original::where('CFNUMPED', $id)->update(['read_only'=>true]);
        }


        $old_ids = OrderDetail::where('DFNUMPED', $id)->pluck('DFCODIGO')->toArray();
        $toDelete = array_diff($old_ids, $data['ids']);
        // dd($toDelete);
        if (isset($toDelete) and count($toDelete)>0) {
            // dd('DENTRO de delete');
            OrderDetail::where('DFNUMPED', $id)->whereIn('DFCODIGO', $toDelete)->delete();
        }
        // dd('fuera de delete');
        if (isset($data['details'])) {
            foreach ($data['details'] as $key => $detail) {
                if (in_array($detail['DFCODIGO'], $old_ids)) {
                    OrderDetail::where('DFNUMPED', $id)->where('DFCODIGO', $detail['DFCODIGO'])->update($detail);
                } else {
                    OrderDetail::create($detail);
                }
            }
        }
        // Si la peticion es ajax
        if (request()->ajax()) {
            $message = "Los datos se guardaron correctamente";
            return response()->json(['id' => $id, 'message' => $message]);
        }
        
        return redirect()->route( 'orders.show' , $id);

        if (isset($data['last_page']) && $data['last_page'] != '') {
            return redirect()->to($data['last_page']);
        }
        return redirect()->route('orders.index');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        $model = Order::findOrFail($id);
        $model->delete();
        $message = 'El pedido fue eliminado';
        if (\Request::ajax()) {
            return response()->json(['id' => $model->CFNUMPED, 'message' => $message]);
        }
        if (request()->ajax()) { return $model; }
        \Session::flash('message', $message);
        return redirect()->route('orders.index');
    }

    /**
     * CREA UN PDF EN EL NAVEGADOR
     * @param  [integer] $id [Es el id de la cotizacion]
     * @return [pdf]     [Retorna un pdf]
     */
    public function print($id)
    {
        $model = Order::findOrFail($id);
        $original = $model->original;
        if ($original) {
            if ($original->print_count == 0) {
                $original->printed_at = now();
                $original->printed_by = auth()->id();
            }
            $original->print_count += 1;
            $original->save();
        }
        $pdf = \PDF::loadView('pdfs.orders', compact('model'));
        return $pdf->stream();
    }
    public function print_note($id)
    {
        $model = Order::findOrFail($id);
        $pdf = \PDF::loadView('pdfs.notes', compact('model'));
        return $pdf->stream();
    }
    public function print_original($id)
    {
        $model = Order::findOrFail($id);
        $pdf = \PDF::loadView('pdfs.original', compact('model'));
        return $pdf->stream();
    }

    public function activar_pedido($id)
    {
        $model = Original::where('CFNUMPED', $id)->first();
        $model->activated_at = date('Y-m-d H:i:s');
        $model->activated_by = auth()->id();
        $model->read_only = '1';
        $model->save();
        return redirect()->route( 'orders.show' , $id);
    }

    public function cambiarEstado($id)
    {
        $estado = request()->input('estado');
        if (!in_array($estado, ['AUTORIZADO', 'RECHAZADO'])) {
            return response()->json([
                'success' => false,
                'message' => 'Estado inválido'
            ]);
        }
        $model = Order::findOrFail($id);
        if (!$model) {
            return response()->json([
                'success' => false,
                'message' => 'Pedido no encontrado'
            ]);
        }
        // Validación opcional
        if ($model->CFCOTIZA != 'EMITIDO') {
            return response()->json([
                'success' => false,
                'message' => 'El pedido ya fue procesado'
            ]);
        }

        $model->CFCOTIZA = $estado;
        $model->save();

        if ($estado == 'AUTORIZADO') {
            $original = $model->original;
            if ($original) {
                $original->approved_at = now();
                $original->approved_by = auth()->id();
                $original->save();
            }
        }

        return response()->json([
            'success' => true,
            'estado' => $estado
        ]);
        if ($estado == 'RECHAZADO') {
            $original = $model->original;
            if ($original) {
                $original->rejected_at = now();
                $original->rejected_by = auth()->id();
                $original->save();
            }
        }


        return redirect()->route( 'orders.show' , $id);
    }

    // public function por_comprar()
    // {
    //     $fechaLimite = date('Y-d-m 00:00:00', strtotime('-15 days'));
    //     $models = \DB::connection('sqlsrv')->table('PEDDET')
    //         ->join('MAEART', 'PEDDET.DFCODIGO', '=', 'MAEART.ACODIGO')
    //         ->join('PEDCAB', 'PEDCAB.CFNUMPED', '=', 'PEDDET.DFNUMPED')
    //         ->join('STKART', 'PEDDET.DFCODIGO', '=', 'STKART.STCODIGO')
    //         ->where('PEDCAB.CFFECDOC', '>=', $fechaLimite)
    //         ->where('PEDCAB.CFCOTIZA', 'AUTORIZADO')
    //         ->select('MAEART.ACODIGO', 'MAEART.ADESCRI', 'MAEART.AUNIDAD', 'STKART.STSKDIS',
    //             \DB::raw('STRING_AGG(PEDCAB.CFNUMPED, \', \') as numeros_pedidos'),
    //             \DB::raw('SUM(PEDDET.DFCANTID) as total_cantidad'),
    //             \DB::raw('SUM(PEDDET.DFCANTID) - STKART.STSKDIS as diferencia'))
    //         ->distinct()
    //         ->groupBy('MAEART.ACODIGO', 'MAEART.ADESCRI', 'MAEART.AUNIDAD', 'STKART.STSKDIS')
    //         ->havingRaw('SUM(PEDDET.DFCANTID) - STKART.STSKDIS > 0') // Filtrar registros con diferencia mayor a cero
    //         ->orderBy('diferencia', 'desc')
    //         ->get();
    //     return view('products.por_comprar', compact('models'));
    // }

    public function por_comprar()
    {
        $fechaLimite = date('Y-d-m 00:00:00', strtotime('-15 days'));

        $models = \DB::connection('sqlsrv')->table('PEDDET')
            ->join('MAEART', 'PEDDET.DFCODIGO', '=', 'MAEART.ACODIGO')
            ->join('PEDCAB', 'PEDCAB.CFNUMPED', '=', 'PEDDET.DFNUMPED')
            ->join('STKART as stk01', function ($join) {
                $join->on('PEDDET.DFCODIGO', '=', 'stk01.STCODIGO')
                     ->where('stk01.STALMA', '=', '01');
            })
            ->where('PEDCAB.CFFECDOC', '>=', $fechaLimite)
            ->where('PEDCAB.CFCOTIZA', 'AUTORIZADO')
            ->select(
                'MAEART.ACODIGO',
                'MAEART.ADESCRI',
                'MAEART.AUNIDAD',
                \DB::raw('ISNULL(stk01.STSKDIS, 0) as stock_01'),
                \DB::raw('STRING_AGG(PEDCAB.CFNUMPED, \', \') as numeros_pedidos'),
                \DB::raw('SUM(PEDDET.DFCANTID) as total_cantidad'),
                // Faltante considerando solo Stock SJM (almacén 01)
                \DB::raw('CASE 
                            WHEN SUM(PEDDET.DFCANTID) - ISNULL(stk01.STSKDIS, 0) > 0 
                            THEN SUM(PEDDET.DFCANTID) - ISNULL(stk01.STSKDIS, 0)
                            ELSE 0 END as diferencia')
            )
            ->groupBy(
                'MAEART.ACODIGO',
                'MAEART.ADESCRI',
                'MAEART.AUNIDAD',
                'stk01.STSKDIS'
            )
            ->havingRaw('SUM(PEDDET.DFCANTID) - ISNULL(stk01.STSKDIS, 0) > 0')
            ->orderBy('diferencia', 'desc')
            ->get();

        return view('products.por_comprar', compact('models'));
    }

    /**
     * Calcula el stock SJM, la demanda de pedidos AUTORIZADOS (15 días),
     * otros pedidos que requieren el mismo producto y la rotación mensual (90 días)
     * para los productos del pedido actual.
     *
     * @param  \App\Order  $model
     * @return \Illuminate\Support\Collection
     */
    public function getStockComprasInfo($model)
    {
        // Códigos de productos del pedido
        $codigos = $model->details->pluck('DFCODIGO')->unique()->values()->toArray();
        if (empty($codigos)) {
            return collect();
        }

        $fechaLimite = date('Y-d-m 00:00:00', strtotime('-15 days'));
        $fechaInicioRotacion = date('Y-d-m 00:00:00', strtotime('-89 days'));
        $fechaFin = date('Y-d-m 23:59:59');

        // 1. Stock SJM (almacén 01) por producto
        $stocks = \DB::connection('sqlsrv')
            ->table('STKART')
            ->whereIn('STCODIGO', $codigos)
            ->where('STALMA', '01')
            ->pluck('STSKDIS', 'STCODIGO');

        // 2. Demanda de pedidos AUTORIZADOS (últimos 15 días)
        $demandas = \DB::connection('sqlsrv')
            ->table('PEDDET')
            ->join('PEDCAB', 'PEDCAB.CFNUMPED', '=', 'PEDDET.DFNUMPED')
            ->whereIn('PEDDET.DFCODIGO', $codigos)
            ->where('PEDCAB.CFFECDOC', '>=', $fechaLimite)
            ->where('PEDCAB.CFCOTIZA', 'AUTORIZADO')
            ->select(
                'PEDDET.DFCODIGO',
                \DB::raw('SUM(PEDDET.DFCANTID) as total_demanda'),
                \DB::raw('STRING_AGG(PEDCAB.CFNUMPED, \', \') as pedidos')
            )
            ->groupBy('PEDDET.DFCODIGO')
            ->get();

        // 3. Rotación: ventas de los últimos 90 días → promedio mensual
        $rotaciones = \DB::connection('sqlsrv')
            ->table('FACDET as D')
            ->join('FACCAB as F', function ($join) {
                $join->on('F.CFTD', '=', 'D.DFTD')
                     ->on('F.CFNUMSER', '=', 'D.DFNUMSER')
                     ->on('F.CFNUMDOC', '=', 'D.DFNUMDOC');
            })
            ->whereIn('D.DFCODIGO', $codigos)
            ->whereIn('F.CFTD', ['FT', 'BV'])
            ->whereBetween('F.CFFECDOC', [$fechaInicioRotacion, $fechaFin])
            ->select('D.DFCODIGO', \DB::raw('SUM(D.DFCANTID) as cant_ven'))
            ->groupBy('D.DFCODIGO')
            ->get()
            ->keyBy('DFCODIGO');

        $stockInfo = collect();
        foreach ($model->details as $detail) {
            $codigo = $detail->DFCODIGO;
            $stock = (float) ($stocks[$codigo] ?? 0);
            $demandaRow = $demandas->firstWhere('DFCODIGO', $codigo);
            $demandaTotal = (float) ($demandaRow->total_demanda ?? 0);
            $faltante = max(0, $demandaTotal - $stock);

            // Otros pedidos AUTORIZADOS que requieren el producto (excluye el actual)
            $otrosPedidos = [];
            if ($demandaRow) {
                $otrosPedidos = array_values(array_filter(
                    explode(', ', $demandaRow->pedidos),
                    function ($p) use ($model) {
                        return trim($p) != $model->CFNUMPED;
                    }
                ));
            }

            // Rotación promedio mensual (ventas 90 días / 90 * 30)
            $rot = $rotaciones->get($codigo);
            $cantVen = (float) ($rot->cant_ven ?? 0);
            $promMes = round(($cantVen / 90) * 30, 2);

            // Stock libre después de cubrir la demanda autorizada
            $stockLibre = $stock - $demandaTotal;

            // Lógica de colores:
            // - 'comprar'  (rojo): el stock NO cubre la demanda autorizada (faltante > 0)
            // - 'atencion' (amarillo): cubre la demanda pero el stock libre es menor a 1 mes de rotación → conviene reabastecer
            // - 'ok'       (verde): cubre la demanda y queda ≥ 1 mes de rotación de reserva
            if ($faltante > 0) {
                $estado = 'comprar';
            } elseif ($promMes > 0 && $stockLibre < $promMes) {
                $estado = 'atencion';
            } else {
                $estado = 'ok';
            }

            $stockInfo->push((object) [
                'codigo'        => $codigo,
                'descripcion'   => $detail->DFDESCRI,
                'unidad'        => $detail->DFUNIDAD,
                'cantidad'      => (float) $detail->DFCANTID,
                'stock_sjm'     => $stock,
                'demanda_total' => $demandaTotal,
                'faltante'      => $faltante,
                'otros_pedidos' => $otrosPedidos,
                'rotacion_mes'  => $promMes,
                'stock_libre'   => $stockLibre,
                'estado'        => $estado,
            ]);
        }

        return $stockInfo;
    }

    /**
     * Retorna el contenido del modal de stock/compras actualizado (AJAX)
     * junto con los estados de los productos para repintar la tabla de detalle.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function stockComprasContent($id)
    {
        $model = Order::findOrFail($id);
        // Solo aplica para pedidos AUTORIZADO o PARCIAL
        if (!in_array($model->CFCOTIZA, ['AUTORIZADO', 'PARCIAL'])) {
            return response()->json([
                'modal_html' => '<div class="alert alert-info mb-0">Este pedido no requiere verificación de stock.</div>',
                'estados'    => [],
                'criticos'   => 0,
                'atencion'   => 0,
            ]);
        }

        $stockInfo = $this->getStockComprasInfo($model);
        $html = view('orders.partials.stock_modal_content', compact('stockInfo', 'model'))->render();

        $estados = [];
        foreach ($stockInfo as $item) {
            $estados[$item->codigo] = $item->estado;
        }
        $criticos = $stockInfo->filter(function($item) { return $item->estado == 'comprar'; })->count();
        $atencion = $stockInfo->filter(function($item) { return $item->estado == 'atencion'; })->count();

        return response()->json([
            'modal_html' => $html,
            'estados'    => $estados,
            'criticos'   => $criticos,
            'atencion'   => $atencion,
        ]);
    }

    public function get_picking($qr)
    {
        // Define la fecha límite
        $fechaLimite = date('Y-m-d 00:00:00', strtotime('-15 days'));

        // Extrae el order_id y los códigos de producto
        $vals = explode('|', $qr);
        $order_id = str_pad(array_shift($vals), 7, "0", STR_PAD_LEFT);
        $data['order'] = Order::findOrFail($order_id);

        // Obtiene los códigos de producto
        $p_ids = collect($vals)->map(function ($val) {
            return explode(' ', $val)[0];
        });

        // Carga productos relacionados
        $data['products'] = Product::with('lockers', 'stocks')->whereIn('ACODIGO', $p_ids)->get();

        // Inicializa resultados con 0
        $resultados = array_fill_keys($p_ids->toArray(), 0);
/*
        // Realiza una sola consulta para todos los códigos de productos
        $pickings = \DB::table('pickings')
            ->where(function ($query) use ($p_ids) {
                foreach ($p_ids as $codigoProducto) {
                    $query->orWhereRaw("JSON_CONTAINS(details, JSON_OBJECT('codigo', ?))", [$codigoProducto]);
                }
            })
            ->where('is_invoiced', 0)
            ->where('created_at', '>=', $fechaLimite)
            ->get();

        // Sumar pl para cada código
        foreach ($pickings as $picking) {
            $detalles = json_decode($picking->details);

            foreach ($detalles as $item) {
                if (isset($resultados[$item->codigo])) { // Solo sumar si el código existe en resultados
                    $resultados[$item->codigo] += $item->pl; // Acumula el valor de pl
                }
            }
        }
*/
        // Obteniendo los productos en pickings
        // Filtrar registros que coincidan con los códigos de producto y cuyo campo invoiced_at sea null
        $picking_details = PickingDetail::whereIn('codigo', $p_ids)
                                   ->whereNull('invoiced_at')
                                   ->where('created_at', '>=', $fechaLimite)
                                   ->groupBy('codigo')
                                   ->selectRaw('codigo, SUM(quantity) as total_quantity')
                                   ->get();
        
        // Inicializar un array con todos los códigos de producto a 0
        // $resultados = array_fill_keys($p_ids->toArray(), 0);
        
        // Actualizar los valores en $resultados con las sumas obtenidas
        foreach ($picking_details as $detail) {
            $resultados[$detail->codigo] = $detail->total_quantity;
        }

        $data['in_pickings'] = $resultados;

        return response()->json($data);
    }
    public function prepareData($data)
    {
        // dd($data);
        // $last_ot = Order::orderBy('CFNUMPED','desc')->first();
        // $data['CFNUMPED'] = str_pad((intval($last_ot->CFNUMPED) + 1), 7, "0", STR_PAD_LEFT);
        $data['CFPORDESES'] = 0;
        $data['CFPUNVEN'] = '01';
        $data['CFESTADO'] = 'V';
        $data['CFCOTIZA'] = 'EMITIDO';
        $data['ids'] = [];
        // $data['CFCODMON'] = 'MN';
        $data['CFUSER'] = \Auth::user()->user_code;
        $data['CFIMPORTE'] = 0;
        $data['CFDESVAL'] = 0;
        $data['CFIGV'] = 0;
        $item = 0;
        $vbruto = 0;
        if (isset($data['details'])) {
            foreach ($data['details'] as $key => $detail) {
                $item += 1;
                unset($data['details'][$key]['value']);
                unset($data['details'][$key]['price']);
                unset($data['details'][$key]['CFPORDESCL']);
                $data['details'][$key]['DFNUMPED'] = $data['CFNUMPED'];
                $data['details'][$key]['DFSECUEN'] = str_pad((intval($item)), 3, "0", STR_PAD_LEFT);
                // $data['details'][$key]['DFDESCRI'] = 
                $data['details'][$key]['DFIGVPOR'] = 18;
                $data['details'][$key]['DFARTIGV'] = 0;
                // $igv_por = $data['details'][$key]['DFIGVPOR'];
                $igv_dec = $data['details'][$key]['DFIGVPOR']/100;
                $data['details'][$key]['DFALMA'] = '01';
                $data['details'][$key]['DFSALDO'] = $detail['DFCANTID'];

                $vbruto += round($detail['DFCANTID']*$detail['DFPREC_ORI'], 2); // valor bruto
                $vventa = $detail['DFCANTID']*$detail['DFPREC_ORI']; // valor de item antes del descuento
                $data['details'][$key]['DFDESCLI'] = $vventa*$data['CFPORDESCL']/100;
                $vventa = round($vventa - $data['details'][$key]['DFDESCLI'], 6); // valor de item luego del descuento cliente
                $data['details'][$key]['DFDESESP'] = $vventa*$data['CFPORDESES']/100;
                $vventa = round($vventa - $data['details'][$key]['DFDESESP'], 6); // valor de item luego del descuento especial
                $data['details'][$key]['DFDESCTO'] = $vventa*$detail['DFPORDES']/100;
                $vventa = round($vventa - $data['details'][$key]['DFDESCTO'], 6); // valor de item luego del descuento por item
                $pitem = round((1+$igv_dec)*$vventa, 6);
                $data['details'][$key]['DFPREC_VEN'] = $pitem/$detail['DFCANTID'];
                $data['details'][$key]['DFIGV'] = $pitem - $vventa;
                if ($data['CFCODMON']=='MN') {
                    $data['details'][$key]['DFIMPUS'] = round($pitem/$data['CFTIPCAM'], 6);
                    $data['details'][$key]['DFIMPMN'] = $pitem;
                } else {
                    $data['details'][$key]['DFIMPUS'] = $pitem;
                    $data['details'][$key]['DFIMPMN'] = round($pitem*$data['CFTIPCAM'], 6);
                }
                $data['CFIMPORTE'] += $pitem;
                $data['CFDESVAL'] += $data['details'][$key]['DFDESCLI'] + $data['details'][$key]['DFDESESP'] + $data['details'][$key]['DFDESCTO'];
                $data['CFIGV'] += $data['details'][$key]['DFIGV'];

                $data['ids'][] = $detail['DFCODIGO'];
            }
            $data['CFIMPORTE'] = round($data['CFIMPORTE'], 2);
            $data['CFDESVAL'] = round($data['CFDESVAL'], 2);
            $subtotal = round($vbruto - $data['CFDESVAL'], 2);
            $data['CFIGV'] = round($data['CFIMPORTE'] - $subtotal, 2);
        }
        return $data;
    }

    public function saveOriginal($data)
    {
        $array['CFNUMPED'] = $data['CFNUMPED'];
        $array['discount_2'] = $data['discount_2'];
        $array['content'] = $data;

        $where = ['CFNUMPED' => $data['CFNUMPED']];
        return Original::updateOrCreate($where, $array);
    }

    public function get_invoices($id)
    {
        // $id = número de pedido (CFNUMPED)
        // conexión a SQL Server (configurada en .env con DB_CONNECTION=sqlsrv)
        $facturas = \DB::connection('sqlsrv')
            ->table('FACCAB as f')
            ->join('COMPROBANTE_CAB as c', function ($join) {
                $join->on(\DB::raw("
                    CASE f.CFTD
                        WHEN 'FT' THEN '01'
                        WHEN 'BV' THEN '03'
                        WHEN 'NC' THEN '07'
                        WHEN 'ND' THEN '08'
                    END
                "), '=', 'c.TIPODOC_COMPROBANTE')
                ->on('f.CFNUMSER', '=', 'c.CFNUMSER')
                ->on(\DB::raw('RIGHT(c.CFNUMDOC, 7)'), '=', 'f.CFNUMDOC');
            })
            ->select(
                'f.CFTD as tipo',
                'f.CFNUMSER as serie',
                'f.CFNUMDOC as numero',
                'f.CFFECDOC as fecha',
                'f.CFNOMBRE as cliente',
                'f.CFCODCLI as ruc',
                'f.CFRFNUMSER as guia_serie',
                'f.CFRFNUMDOC as guia_numero',
                'f.CFTEXGUIA as guia',
                'c.IMPORTE_TOTAL_VENTA as importe',
                'c.MONEDA as moneda',
                'c.ESTADO_COMPROBANTE as estado',
                'c.RUTA_COMPROBANTE as ruta'
            )
            ->where('f.CFNROPED', $id)
            ->get();

        return view('orders.invoices', compact('facturas', 'id'));
    }

    public function get_guia($id)
    {
        $cab = \DB::connection('sqlsrv')->table('GREMISION_CAB as g')
            ->leftJoin('FACCAB as f', 'f.CFTEXGUIA', '=', 'g.GRECANUMDOC')
            ->leftJoin('PEDCAB as p', 'p.CFNUMPED', '=', 'f.CFNROPED')
            ->where('g.GRECANUMDOC', $id)
            ->select(
                'g.*',
                'f.CFTD as FAC_TIPO',
                'f.CFNUMSER as FAC_SERIE',
                'f.CFNUMDOC as FAC_NUMERO',
                'f.CFNROPED as FAC_PEDIDO',
                'p.CFNUMPED',
                'p.CFNOMBRE',
                'p.CFDIRECC',
                'p.CFFECDOC'
            )
            ->first();

        if (!$cab) {
            return back()->with('error', 'Guía no encontrada');
        }

        return view('orders.etiquetas', compact('cab'));
    }

    public function imprimir(Request $request)
    {
        $pedido    = $request->pedido;
        $cliente   = formatearRazonSocialPeru($request->cliente);
        $guia      = $request->guia;
        $direccion = $request->direccion;
        $bultos    = (int) $request->bultos;
        $pesos     = $request->pesos ?? [];
        
        // === GUARDAR EN SESSION LA ÚLTIMA IMPRESIÓN ===
        // (esto se sobrescribe cada vez que imprimes algo nuevo)
        $request->session()->put('etiquetas.last_print', [
            'pedido'    => $pedido,
            'cliente'   => $cliente,
            'guia'      => $guia,
            'direccion' => $direccion,
            'bultos'    => $bultos,
            'pesos'     => $pesos,
        ]);

        $lenCliente = mb_strlen($cliente, 'UTF-8');

        // Valores por defecto (nombre largo)
        $clienteFontH   = 70;   // altura
        $clienteFontW   = 60;   // ancho
        $clienteLines   = 4;    // máximo líneas en ^FB
        $clienteFOx     = 500;  // X en ^FO
        $clienteFOy     = 30;   // Y en ^FO

        if ($lenCliente <= 25) {
            // Nombre corto → lo hacemos BIEN grande
            $clienteFontH = 95;
            $clienteFontW = 80;
            $clienteLines = 2;   // casi siempre 1–2 líneas
            $clienteFOx   = 520; // un poquito más arriba
        } elseif ($lenCliente <= 45) {
            // Nombre medio
            $clienteFontH = 80;
            $clienteFontW = 70;
            $clienteLines = 3;
            $clienteFOx   = 510;
        } else {
            // Nombre largo (como el de la foto) → parecido a lo que ya tenías
            $clienteFontH = 70;
            $clienteFontW = 60;
            $clienteLines = 4;
            $clienteFOx   = 500;
        }


        $printerIp   = "192.168.1.108";
        $printerPort = 9100;

        // 🚩 NUEVO: leer bultos específicos (opcional)
        $bultosSeleccionados = parsearRangosBultos(
            $request->input('bultos_seleccionados'),
            $bultos
        );

        // Si no se especificó nada válido, imprimimos todos
        if (empty($bultosSeleccionados)) {
            $bultosSeleccionados = range(1, $bultos);
        }

        foreach ($bultosSeleccionados as $i) {

            $peso = $pesos[$i] ?? '0.00';

            $zpl = "
    ^XA
    ^PW812
    ^LL1218
    ^CI28

    ************************************************************
    *   CLIENTE (hasta 4 líneas, tamaño dinámico)              *
    ************************************************************
    ^FO{$clienteFOx},{$clienteFOy}
    ^A0R,{$clienteFontH},{$clienteFontW}
    ^FB1190,{$clienteLines},6,C,0
    ^FD{$cliente}^FS

    ************************************************************
    *   DESTINO + DIRECCIÓN (3 líneas máx)                     *
    ************************************************************
    ^FO400,40
    ^A0R,25,25
    ^FDDESTINO: ^FS

    ^FO250,200
    ^A0R,60,40
    ^FB1000,4,6,L,0
    ^FD{$direccion}^FS

    ************************************************************
    *   GUIA DE REMISIÓN                                       *
    ************************************************************
    ^FO190,40
    ^A0R,25,25
    ^FDGUÍA DE REM.:^FS

    ^FO180,250
    ^A0R,65,65
    ^FD{$guia}^FS

    ************************************************************
    *   BULTO Y PESO                                           *
    ************************************************************
    ^FO50,40
    ^A0R,25,25
    ^FDBULTO:^FS

    ^FO50,200
    ^A0R,65,65
    ^FD{$i} de {$bultos}^FS

    ^FO50,500
    ^A0R,70,70
    ^FD{$peso} kg^FS

    ************************************************************
    *   LOGO 270° (posición que ya probaste)                   *
    ************************************************************
    ^FO50,850
    ^XGLOGO90M.GRF,1,1^FS

    ^XZ

    ";

            $fp = @fsockopen($printerIp, $printerPort, $errno, $errstr, 5);
            if (!$fp) return back()->with('error', "No se pudo conectar: $errstr");

            fwrite($fp, $zpl);
            fclose($fp);
            // echo "bulto $i de $bultos - $peso kg <br>";
        }
        // exit();
        return back()->with('success', 'Etiquetas enviadas a imprimir.');
    }


    /**
     * Calcula los datos del reporte de ventas de productos importados.
     *
     * @return array [models, desdeInput, hastaInput]
     */
    private function getReporteImportadosData()
    {
        // Rango de fechas: por defecto el mes actual
        $desde = request('desde') ? date('Y-d-m 00:00:00', strtotime(request('desde'))) : date('Y-d-m 00:00:00', strtotime('first day of this month'));
        $hasta = request('hasta') ? date('Y-d-m 23:59:59', strtotime(request('hasta'))) : date('Y-d-m 23:59:59');
        $desdeInput = request('desde') ? date('Y-m-d', strtotime(request('desde'))) : date('Y-m-d', strtotime('first day of this month'));
        $hastaInput = request('hasta') ? date('Y-m-d', strtotime(request('hasta'))) : date('Y-m-d');
        // La comparación de FENTREGA usa el mismo formato StarSoft (Y-d-m)
        $hastaComparar = $hasta;

        // 1. Ventas del rango de productos (facturas y boletas) que son importados.
        // Usamos WHERE EXISTS para filtrar solo productos que existen en importaciones,
        // evitando que el join duplique las filas de venta por cada importación del producto.
        $ventas = \DB::connection('sqlsrv')
            ->table('FACDET as d')
            ->join('FACCAB as c', function ($j) {
                $j->on('c.CFTD', '=', 'd.DFTD')
                  ->on('c.CFNUMSER', '=', 'd.DFNUMSER')
                  ->on('c.CFNUMDOC', '=', 'd.DFNUMDOC');
            })
            ->join('MAEART as m', 'm.ACODIGO', '=', 'd.DFCODIGO')
            ->whereIn('c.CFTD', ['FT', 'BV'])
            ->where('c.CFFECDOC', '>=', $desde)
            ->where('c.CFFECDOC', '<=', $hasta)
            ->whereExists(function ($q) {
                $q->selectRaw('1')
                  ->from('IMPORGASDET as ig')
                  ->whereRaw('ig.CCODARTIC = d.DFCODIGO');
            })
            ->select(
                'd.DFCODIGO as codigo',
                'm.ADESCRI as descripcion',
                'm.AUNIDAD as unidad',
                'm.AORIGEN as origen',
                'm.AULTPAISPROV as ult_pais_prov',
                \DB::raw('SUM(d.DFCANTID) as cantidad'),
                \DB::raw('SUM(d.DFIMPMN) as importe_total')
            )
            ->groupBy('d.DFCODIGO', 'm.ADESCRI', 'm.AUNIDAD', 'm.AORIGEN', 'm.AULTPAISPROV')
            ->orderBy('d.DFCODIGO')
            ->get();

        // Códigos de productos vendidos
        $codigos = $ventas->pluck('codigo')->unique()->values()->toArray();

        // 2. Última importación con costo > 0 y FENTREGA <= fin del rango, por producto
        $importaciones = collect();
        if (!empty($codigos)) {
            $lastImports = \DB::connection('sqlsrv')
                ->table('IMPORGASDET as ig')
                ->join('IMPORC as ic', 'ic.CNUMERO', '=', 'ig.CNUMIMPOR')
                ->whereIn('ig.CCODARTIC', $codigos)
                ->where('ig.HCCOSTOUNI', '>', 0)
                ->where('ic.FENTREGA', '<=', $hastaComparar)
                ->get([
                    'ig.CCODARTIC as codigo',
                    'ig.CNUMIMPOR as importacion',
                    'ig.NCANTIDAD as cant_importada',
                    'ig.NVALOR as valor_fob',
                    'ig.HCFLETE as flete',
                    'ig.HCCSEGURO as seguro',
                    'ig.HCGASTOSVPE as gastos_vpe',
                    'ig.HCGASAGEN as gastos_agente',
                    'ig.HCAGADUANA as gastos_aduan',
                    'ig.HCADVAL as ad_valorem',
                    'ig.HCTRANSPORTE as transporte',
                    'ig.HCGASBAN as gastos_banc',
                    'ig.HCCOSTOTOT as costo_total',
                    'ig.HCCOSTOUNI as costo_unit',
                    'ic.FEMISION as fecha_imp',
                    'ic.FENTREGA as fecha_ingreso',
                    'ic.CDESPROVE as proveedor',
                    'ic.NTIPCAMBI as tipo_cambio'
                ])
                ->sortByDesc('fecha_ingreso')
                ->groupBy('codigo')
                ->map(function ($grupo) {
                    // Última importación con costo > 0 anterior a la venta (la más reciente)
                    return $grupo->first();
                });

            $importaciones = $lastImports;
        }

        // 3. Precios de lista para los productos
        $precios = \DB::connection('sqlsrv')
            ->table('LISTA_PRECIOS')
            ->whereIn('COD_ARTI', $codigos)
            ->where('COD_LISPRE', '0001')
            ->get()
            ->keyBy('COD_ARTI');

        // 4. Armar el reporte combinando ventas + importación + precio lista
        $models = collect();
        foreach ($ventas as $v) {
            $imp = isset($importaciones[$v->codigo]) ? $importaciones[$v->codigo] : null;
            $precio = isset($precios[$v->codigo]) ? $precios[$v->codigo] : null;

            $cantidad = (float) $v->cantidad;
            $ventaTotal = (float) $v->importe_total;
            $precioLista = $precio ? (float) $precio->PRE_ACT : 0;
            $precioVenta = $cantidad > 0 ? $ventaTotal / $cantidad : 0;

            // Costos de importación (USD)
            $cantImportada = $imp ? (float) $imp->cant_importada : 0;
            $fobGlobal = $imp ? (float) $imp->valor_fob : 0;
            $fobUnit = $cantImportada > 0 ? $fobGlobal / $cantImportada : 0;
            $flete = $imp ? (float) $imp->flete : 0;
            $seguro = $imp ? (float) $imp->seguro : 0;
            $gastosVpe = $imp ? (float) $imp->gastos_vpe : 0;
            $gastosAgente = $imp ? (float) $imp->gastos_agente : 0;
            $gastosAduana = $imp ? (float) $imp->gastos_aduan : 0;
            $adValorem = $imp ? (float) $imp->ad_valorem : 0;
            $transporte = $imp ? (float) $imp->transporte : 0;
            $gastosBanc = $imp ? (float) $imp->gastos_banc : 0;
            $costoUnitUsd = $imp ? (float) $imp->costo_unit : 0;
            $tipoCambio = $imp ? (float) $imp->tipo_cambio : 0;

            // País de origen: AORIGEN (si tiene valor), sino el último país del proveedor
            $paisOrigen = trim((string) ($v->origen ?? ''));
            if ($paisOrigen === '' || $paisOrigen === ' ') {
                $paisOrigen = trim((string) ($v->ult_pais_prov ?? ''));
            }
            if ($paisOrigen === '') {
                $paisOrigen = '-';
            }

            // Conversión a soles para los resultados
            $costoUnitSoles = $costoUnitUsd * $tipoCambio;
            $costoVendidoSoles = $costoUnitSoles * $cantidad;
            $ganancia = $ventaTotal - $costoVendidoSoles;
            $margen = $ventaTotal > 0 ? ($ganancia / $ventaTotal) * 100 : 0;

            $models->push((object) [
                'codigo'          => $v->codigo,
                'descripcion'     => $v->descripcion,
                'unidad'          => $v->unidad,
                'pais_origen'     => $paisOrigen,
                'importacion'     => $imp ? $imp->importacion : '-',
                'proveedor'       => $imp ? $imp->proveedor : '-',
                'fob_global'      => $fobGlobal,
                'fob_unit'        => $fobUnit,
                'flete'           => $flete,
                'seguro'          => $seguro,
                'gastos_vpe'      => $gastosVpe,
                'gastos_agente'   => $gastosAgente,
                'gastos_aduan'    => $gastosAduana,
                'ad_valorem'      => $adValorem,
                'transporte'      => $transporte,
                'gastos_banc'     => $gastosBanc,
                'costo_unit_usd'  => $costoUnitUsd,
                'tipo_cambio'     => $tipoCambio,
                'costo_unit_sol'  => $costoUnitSoles,
                'fecha_ingreso'   => $imp ? $imp->fecha_ingreso : null,
                'cant_importada'  => $cantImportada,
                'cantidad'        => $cantidad,
                'precio_lista'    => $precioLista,
                'precio_venta'    => $precioVenta,
                'importe_total'   => $ventaTotal,
                'costo_vendido'   => $costoVendidoSoles,
                'ganancia'        => $ganancia,
                'margen'          => $margen,
            ]);
        }

        return ['models' => $models, 'desdeInput' => $desdeInput, 'hastaInput' => $hastaInput];
    }

    /**
     * Reporte de ventas de productos importados en un rango de fechas.
     *
     * @return \Illuminate\Http\Response
     */
    public function reporteImportados()
    {
        $data = $this->getReporteImportadosData();
        return view('orders.reporte_importados', $data);
    }

    /**
     * Descarga en Excel el reporte de ventas de productos importados.
     *
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    public function reporteImportadosExcel()
    {
        $data = $this->getReporteImportadosData();
        $models = $data['models'];
        $desdeInput = $data['desdeInput'];
        $hastaInput = $data['hastaInput'];

        $nombre = 'reporte_importados_' . $desdeInput . '_' . $hastaInput . '.xlsx';
        return Excel::download(new ProductsExport('orders.excel_importados', $models), $nombre);
    }

    public function cargarLogo()
    {
        $printerIp   = "192.168.1.108";
        $printerPort = 9100;

        $zpl = file_get_contents(public_path('logo_90_half_medium.grf.txt'));

        $fp = fsockopen($printerIp, $printerPort, $errno, $errstr, 5);

        if (!$fp) {
            return "Error conectando: $errstr ($errno)";
        }

        fwrite($fp, $zpl);
        fclose($fp);

        return "Logo cargado correctamente en la impresora.";
    }

}
