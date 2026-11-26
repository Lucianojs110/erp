<div class="modal fade" id="update_price_modal" tabindex="-1" role="dialog">

    <div class="modal-dialog" role="document">

        <div class="modal-content">

            <div class="modal-header">

                <button type="button" class="close no-print" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>

                <h4 class="modal-title">
                    <i class="fa fa-refresh"></i>
                    Actualización de precios
                </h4>

            </div>

            @can('product.update')
                <div class="modal-body" style="padding: 25px;">

                    {!! Form::open([
                        'url' => action('ProductController@selectionUpdate'),
                        'method' => 'POST',
                        'id' => 'selection-update-form',
                        'class' => 'product_form',
                        'files' => true,
                    ]) !!}

                    @csrf

                    <p class="text-muted" style="margin-bottom: 20px;">
                        Modificá los precios de los productos seleccionados
                        mediante un porcentaje o un valor fijo.
                    </p>

                    {{-- TIPO DE ACTUALIZACION --}}

                    <div class="form-group">

                        <label for="typeOfUpdate">
                            Tipo de actualización
                        </label>

                        <select class="form-control" id="typeOfUpdate" name="typeOfUpdate">

                            <option value="percentage" selected>
                                Porcentaje (%)
                            </option>

                            <option value="fixed">
                                Valor fijo
                            </option>

                        </select>

                    </div>

                    {{-- PORCENTAJE --}}

                    <div id="percentageValue">

                        <div class="form-group">

                            <label for="increment-percent">
                                Porcentaje de actualización
                            </label>

                            <div class="input-group">

                                {!! Form::number('increment-percent', 0, [
                                    'class' => 'form-control',
                                    'required',
                                    'id' => 'increment-percent',
                                    'placeholder' => '0',
                                    'step' => '0.01',
                                    'min' => '-100',
                                ]) !!}

                                <span class="input-group-addon">%</span>

                            </div>

                        </div>

                    </div>

                    {{-- VALOR FIJO --}}

                    <div id="fixedValue" style="display: none;">

                        <div class="form-group">

                            <label for="fixed-value">
                                Importe a sumar o restar
                            </label>

                            {!! Form::number('fixed-value', 0, [
                                'class' => 'form-control',
                                'required',
                                'id' => 'fixed-value',
                                'placeholder' => '0',
                                'step' => '0.01',
                            ]) !!}

                        </div>

                    </div>

                    {{-- AYUDA --}}

                    <div class="alert alert-info" style="padding: 12px; margin-top: 15px;">

                        <i class="fa fa-info-circle"></i>

                        Utilizá valores positivos para aumentar los
                        precios y negativos para disminuirlos.

                    </div>

                    {{-- EJEMPLO --}}

                    <div
                        style="
                        background: #f8fafc;
                        border: 1px solid #e2e8f0;
                        border-radius: 6px;
                        padding: 20px;
                        margin-top: 20px;
                    ">

                        <h5 style="margin-top: 0; margin-bottom: 20px;">
                            <strong>Ejemplo de actualización</strong>
                        </h5>

                        <div class="row">

                            <div class="col-xs-5">

                                <label class="text-muted">
                                    Precio inicial
                                </label>

                                <input class="form-control text-center" id="example-initial-value"
                                    name="example-initial-value" type="number" value="20" disabled
                                    style="font-size: 20px; height: 45px;" />

                            </div>

                            <div class="col-xs-2 text-center" style="padding-top: 35px;">

                                <i class="fa fa-arrow-right text-muted"></i>

                            </div>

                            <div class="col-xs-5">

                                <label class="text-muted">
                                    Precio actualizado
                                </label>

                                <input class="form-control text-center" id="example-end-value" name="example-end-value"
                                    type="number" value="20" disabled
                                    style="
                                        font-size: 20px;
                                        font-weight: bold;
                                        height: 45px;
                                        background: #fff;
                                    " />

                            </div>

                        </div>

                        <div id="price-update-summary" class="text-center text-muted" style="margin-top: 15px;">

                            Sin modificaciones

                        </div>

                    </div>

                    <input type="hidden" name="products-ids" id="products-ids" value="" />

                    {!! Form::close() !!}

                </div>

                <div class="modal-footer">

                    <button type="button" class="btn btn-default" data-dismiss="modal">

                        Cancelar

                    </button>

                    <button type="button" id="submitBtn" data-toggle="modal" data-target="#confirm-submit"
                        class="btn btn-primary">

                        <i class="fa fa-check"></i>
                        Actualizar precios

                    </button>

                </div>
            @endcan

        </div>

    </div>

</div>
