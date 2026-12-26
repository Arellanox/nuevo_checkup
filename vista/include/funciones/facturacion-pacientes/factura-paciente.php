<div class="modal fade" id="modalFacturaPaciente" tabindex="-1" aria-labelledby="filtrador" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header header-modal">
                <h5 class="modal-title">Factura: <strong id="nombre-paciente-factura"></strong></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>Captura los datos fiscales del receptor o selecciona un receptor genérico.</p>
                <form class="row" id="formularioPacienteFactura">
                    <div class="col-12 d-flex flex-wrap gap-2 mb-3">
                        <button type="button" class="btn btn-outline-secondary" id="usar-datos-genericos-factura">
                            Usar datos genéricos nacionales
                        </button>
                        <button type="button" class="btn btn-outline-secondary" id="usar-receptor-extranjero-factura">
                            Extranjero (RFC genérico)
                        </button>
                    </div>
                    <div class="col-12 col-lg-6">
                        <label for="razon-social-factura" class="form-label">Razón social</label>
                        <input type="text" name="razon_social" id="razon-social-factura" value="" class="form-control input-form">
                    </div>
                    <div class="col-12 col-lg-6">
                        <label for="domicilio-factura" class="form-label">Código postal</label>
                        <input type="text" name="domicilio" id="domicilio-factura" value="" class="form-control input-form">
                    </div>
                    <div class="col-12 col-lg-6">
                        <label for="regimen_fiscal-factura" class="form-label">Regimen fiscal</label>
                        <!-- <input type="text" name="domicilio" value="" class="form-control input-form"> -->
                        <select name="regimen_fiscal" id="regimen_fiscal-factura" class="input-form form-select"></select>
                    </div>
                    <div class="col-12 col-lg-6">
                        <label for="rfc" class="form-label">RFC</label>
                        <input type="text" name="rfc" value="" class="form-control input-form" id="rfc-factura">
                    </div>
                    <div class="col-12 col-lg-6">
                        <label for="uso-factura" class="form-label">Uso</label>
                        <!-- <input type="text" name="domicilio" value="" class="form-control input-form"> -->
                        <select name="uso" id="uso-factura" class="input-form form-select"></select>
                    </div>
                    <div class="col-12 col-lg-6">
                        <label for="metodo_pago" class="form-label">Método de pago</label>
                        <!-- <input type="text" name="domicilio" value="" class="form-control input-form"> -->
                        <!-- <select name="metodo_pago" class="input-form form-select">
                            <option>Seleccione un metodo de pago...</option>
                            <option value="1">PUE</option>
                            <option value="2">PDD</option>
                        </select> -->
                        <p>PUE</p>
                    </div>
                </form>
            </div>
            <div class="modal-footer" style="zoom:90%">
                <button type="button" class="btn btn-cancelar" data-bs-dismiss="modal">
                    <i class="bi bi-arrow-left-short"></i> Cerrar
                </button>
                <button type="submit" form="formularioPacienteFactura" class="btn btn-pantone-7408">
                    <i class="bi bi-box-arrow-down"></i> Guardar y pagar
                </button>
            </div>
        </div>
    </div>
</div>