var turnoReceptorCfdiContado = 0;
var opcionesReceptorCfdiContadoCargadas = false;

$(document).on('click', '.btn-timbrar-cfdi', function (event) {
    event.preventDefault();
    event.stopPropagation();

    const button = $(this);
    const turnoId = Number(button.data('turno'));
    if (!Number.isInteger(turnoId) || turnoId <= 0) {
        alertToast('No se pudo identificar el turno', 'error', 4000);
        return;
    }

    if (Number(button.data('facturado')) === 1) {
        cancelarCfdiTurno(turnoId);
        return;
    }

    abrirModalReceptorCfdi(turnoId, button);
});

$(document).on('input', '#cfdiReceptorRfc', function () {
    $(this).val($(this).val().toUpperCase());
    actualizarModoReceptorCfdi();
});

$(document).on('click', '#cfdiReceptorPublico', function () {
    $('#cfdiReceptorRfc').val('XAXX010101000');
    $('#cfdiReceptorRazonSocial').val('PUBLICO EN GENERAL');
    actualizarModoReceptorCfdi();
});

$(document).on('click', '#cfdiReceptorExtranjero', function () {
    $('#cfdiReceptorRfc').val('XEXX010101000');
    $('#cfdiReceptorRazonSocial').val('');
    actualizarModoReceptorCfdi();
});

$(document).on('click', '#guardarReceptorCfdi, #timbrarReceptorCfdi', function () {
    const shouldStamp = this.id === 'timbrarReceptorCfdi';
    guardarReceptorCfdiContado(shouldStamp);
});

function abrirModalReceptorCfdi(turnoId, button) {
    button.prop('disabled', true);
    Promise.all([
        opcionesReceptorCfdiContadoCargadas
            ? Promise.resolve()
            : rellenarSelect('#cfdiReceptorRegimen', 'sat_regimen_api', 1, 'ID_REGIMEN', 'REGIMEN_FISCAL'),
        opcionesReceptorCfdiContadoCargadas
            ? Promise.resolve()
            : rellenarSelect('#cfdiReceptorUso', 'cfdi_api', 1, 'ID_CFDI', 'CLAVE.DESCRIPCION')
    ]).then(function () {
        if (!$('#cfdiReceptorRegimen option').length || !$('#cfdiReceptorUso option').length) {
            throw new Error('No se pudieron cargar los catálogos fiscales.');
        }
        opcionesReceptorCfdiContadoCargadas = true;
        if (!$('#cfdiReceptorRegimen option[value=""]').length) {
            $('#cfdiReceptorRegimen').prepend(new Option('Selecciona el régimen fiscal', ''));
        }
        if (!$('#cfdiReceptorUso option[value=""]').length) {
            $('#cfdiReceptorUso').prepend(new Option('Selecciona el uso de CFDI', ''));
        }
        $.ajax({
            url: `${http}${servidor}/${appname}/api/facturacion_receptores_api.php`,
            data: { api: 2, turno_id: turnoId },
            dataType: 'json',
            type: 'POST',
            success: function (result) {
                if (!result || !result.response || result.response.code !== 1) {
                    const message = result && result.response
                        ? (result.response.msj || 'No se pudieron cargar los datos fiscales del paciente.')
                        : 'Respuesta inválida del servicio de receptores.';
                    button.prop('disabled', false);
                    alertMensaje('error', 'No se abrió el formulario fiscal', message);
                    return;
                }

                const profile = result.response.data || {};
                $.ajax({
                    url: `${http}${servidor}/${appname}/api/facturacion_cfdi_api.php`,
                    data: { api: 5, turno_id: turnoId },
                    dataType: 'json',
                    type: 'POST',
                    success: function (paymentResult) {
                        if (!paymentResult || !paymentResult.response || paymentResult.response.code !== 1) {
                            const message = paymentResult && paymentResult.response
                                ? (paymentResult.response.msj || 'No se pudo determinar la forma de pago del ticket.')
                                : 'Respuesta inválida al consultar la forma de pago.';
                            alertMensaje('error', 'No se abrió el formulario fiscal', message);
                            return;
                        }

                        const paymentData = paymentResult.response.data || {};
                        const paymentSelect = $('#cfdiFormaPago').empty();
                        paymentSelect.prop('disabled', false);
                        paymentSelect.append(new Option('Selecciona la forma de pago', ''));
                        Object.keys(paymentData.formas_pago_disponibles || {}).forEach(function (code) {
                            paymentSelect.append(new Option(
                                `${code} - ${paymentData.formas_pago_disponibles[code]}`,
                                code
                            ));
                        });
                        const formsWithMaximumAmount = paymentData.formas_pago_mayor_monto || [];
                        const isMixedPayment = Boolean(paymentData.es_mixto);
                        const paymentObservations = $('#cfdiObservacionesPagoContenedor');
                        paymentObservations.toggleClass('d-none', !isMixedPayment);
                        $('#cfdiObservacionesPago').val(isMixedPayment ? (paymentData.observaciones || '') : '');
                        if (isMixedPayment && formsWithMaximumAmount.length > 1) {
                            paymentSelect.find('option').each(function () {
                                if (this.value && formsWithMaximumAmount.indexOf(this.value) === -1) {
                                    $(this).prop('disabled', true);
                                }
                            });
                        } else if (isMixedPayment) {
                            paymentSelect.prop('disabled', true);
                        }
                        paymentSelect.val(paymentData.forma_pago || '');

                        turnoReceptorCfdiContado = turnoId;
                        const row = tablaContados.row(button.closest('tr')).data() || {};
                        $('#nombrePacienteCfdi').text(profile.NOMBRE_COMPLETO || row.NOMBRE_COMPLETO || '');
                        $('#cfdiReceptorRfc').val(profile.RFC || 'XAXX010101000');
                        $('#cfdiReceptorRazonSocial').val(profile.RAZON_SOCIAL || 'PUBLICO EN GENERAL');
                        $('#cfdiReceptorCodigoPostal').val(profile.DOMICILIO_FISCAL || '');
                        $('#cfdiReceptorRegimen').val(profile.REGIMEN_FISCAL_ID || '');
                        $('#cfdiReceptorUso').val(profile.USO_CFDI_ID || '');
                        $('#cfdiErrorReceptor').addClass('d-none').text('');
                        actualizarModoReceptorCfdi();
                        $('#modalEmisionCfdiContado').modal('show');
                    },
                    error: function (jqXHR, textStatus, errorThrown) {
                        alertErrorAJAX(jqXHR, textStatus, errorThrown);
                    },
                    complete: function () {
                        button.prop('disabled', false);
                    }
                });
            },
            error: function (jqXHR, textStatus, errorThrown) {
                button.prop('disabled', false);
                alertErrorAJAX(jqXHR, textStatus, errorThrown);
            }
        });
    }).catch(function () {
        button.prop('disabled', false);
        alertToast('No se pudieron cargar los catálogos fiscales.', 'error', 5000);
    });
}

function actualizarModoReceptorCfdi() {
    const rfc = String($('#cfdiReceptorRfc').val() || '').trim().toUpperCase();
    const publicGeneral = !rfc || rfc === 'XAXX010101000';
    const foreign = rfc === 'XEXX010101000';
    $('#cfdiReceptorRegimen option[value=""]').text(
        publicGeneral || foreign ? '616 - Sin obligaciones fiscales (predeterminado)' : 'Selecciona el régimen fiscal'
    );
    $('#cfdiReceptorUso option[value=""]').text(
        publicGeneral || foreign ? 'S01 - Sin efectos fiscales (predeterminado)' : 'Selecciona el uso de CFDI'
    );
    $('#cfdiReceptorRazonSocial').prop('readonly', publicGeneral);
    $('#cfdiReceptorCodigoPostal').prop('readonly', publicGeneral || foreign);
    $('#cfdiReceptorRegimen').prop('disabled', publicGeneral || foreign);
    $('#cfdiReceptorUso').prop('disabled', publicGeneral || foreign);
    if (publicGeneral) {
        $('#cfdiReceptorRfc').val('XAXX010101000');
        $('#cfdiReceptorRazonSocial').val('PUBLICO EN GENERAL');
        $('#cfdiReceptorRegimen').val('');
        $('#cfdiReceptorUso').val('');
    } else if (foreign) {
        $('#cfdiReceptorCodigoPostal').val('');
        $('#cfdiReceptorRegimen').val('');
        $('#cfdiReceptorUso').val('');
    }
}

function guardarReceptorCfdiContado(shouldStamp) {
    const receiver = {
        rfc: String($('#cfdiReceptorRfc').val() || '').trim().toUpperCase() || 'XAXX010101000',
        razon_social: String($('#cfdiReceptorRazonSocial').val() || '').trim(),
        domicilio_fiscal: String($('#cfdiReceptorCodigoPostal').val() || '').trim(),
        regimen_fiscal_id: $('#cfdiReceptorRegimen').val() || '',
        uso_cfdi_id: $('#cfdiReceptorUso').val() || '',
        forma_pago: $('#cfdiFormaPago').val() || ''
    };
    const isGeneric = receiver.rfc === 'XAXX010101000' || receiver.rfc === 'XEXX010101000';
    if (!isGeneric && !validarReceptorCfdiFormulario(receiver)) {
        return;
    }
    if (receiver.rfc === 'XEXX010101000' && !receiver.razon_social) {
        mostrarErrorReceptorCfdi('Captura el nombre del receptor extranjero.');
        return;
    }

    if (shouldStamp) {
        if (!receiver.forma_pago) {
            mostrarErrorReceptorCfdi('Selecciona la forma de pago del CFDI.');
            return;
        }
        timbrarCfdiConReceptor(turnoReceptorCfdiContado, receiver);
        return;
    }

    bloquearAccionesReceptorCfdi(true);
    $('#cfdiErrorReceptor').addClass('d-none').text('');
    $.ajax({
        url: `${http}${servidor}/${appname}/api/facturacion_receptores_api.php`,
        data: {
            api: 3,
            turno_id: turnoReceptorCfdiContado,
            rfc: receiver.rfc,
            razon_social: receiver.razon_social,
            domicilio_fiscal: receiver.domicilio_fiscal,
            regimen_fiscal_id: receiver.regimen_fiscal_id,
            uso_cfdi_id: receiver.uso_cfdi_id
        },
        dataType: 'json',
        type: 'POST',
        success: function (result) {
            if (!result || !result.response || result.response.code !== 1) {
                const message = result && result.response
                    ? (result.response.msj || 'No se pudieron guardar los datos fiscales.')
                    : 'Respuesta inválida del servicio de receptores.';
                mostrarErrorReceptorCfdi(message);
                bloquearAccionesReceptorCfdi(false);
                return;
            }
            bloquearAccionesReceptorCfdi(false);
            $('#modalEmisionCfdiContado').modal('hide');
            alertToast(
                result.response.data.generico
                    ? 'El receptor genérico no requiere guardar un perfil; se conserva como opción predeterminada.'
                    : 'Los datos fiscales del paciente se guardaron.',
                'success',
                5000
            );
        },
        error: function (jqXHR, textStatus, errorThrown) {
            mostrarErrorReceptorCfdi(
                jqXHR.responseJSON && jqXHR.responseJSON.response
                    ? (jqXHR.responseJSON.response.msj || 'No se pudieron guardar los datos fiscales.')
                    : 'No se pudo conectar con el servicio de receptores.'
            );
            bloquearAccionesReceptorCfdi(false);
            alertErrorAJAX(jqXHR, textStatus, errorThrown);
        }
    });
}

function validarReceptorCfdiFormulario(receiver) {
    if (!/^[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}$/.test(receiver.rfc)) {
        mostrarErrorReceptorCfdi('El RFC no tiene un formato válido.');
        return false;
    }
    if (!receiver.razon_social) {
        mostrarErrorReceptorCfdi('Captura la razón social del receptor.');
        return false;
    }
    if (!/^\d{5}$/.test(receiver.domicilio_fiscal)) {
        mostrarErrorReceptorCfdi('Captura un código postal fiscal de cinco dígitos.');
        return false;
    }
    if (!receiver.regimen_fiscal_id || !receiver.uso_cfdi_id) {
        mostrarErrorReceptorCfdi('Selecciona el régimen fiscal y el uso de CFDI.');
        return false;
    }
    return true;
}

function timbrarCfdiConReceptor(turnoId, receiver) {
    bloquearAccionesReceptorCfdi(true);
    $('#cfdiErrorReceptor').addClass('d-none').text('');
    Swal.fire({
        title: 'Timbrando CFDI',
        text: 'Estamos validando los datos y enviando la factura al PAC. Espera un momento.',
        allowOutsideClick: false,
        allowEscapeKey: false,
        didOpen: function () {
            Swal.showLoading();
        }
    });
    $.ajax({
        url: `${http}${servidor}/${appname}/api/facturacion_cfdi_api.php`,
        data: {
            api: 1,
            turno_id: turnoId,
            receptor_rfc: receiver.rfc,
            receptor_razon_social: receiver.razon_social,
            receptor_domicilio_fiscal: receiver.domicilio_fiscal,
            receptor_regimen_fiscal_id: receiver.regimen_fiscal_id,
            receptor_uso_cfdi_id: receiver.uso_cfdi_id,
            receptor_forma_pago: receiver.forma_pago
        },
        dataType: 'json',
        type: 'POST',
        timeout: 65000,
        success: function (result) {
            if (!result || !result.response || result.response.code !== 1) {
                const message = result && result.response
                    ? (result.response.msj || 'No se pudo timbrar el CFDI.')
                    : 'Respuesta inválida del servicio de facturación.';
                Swal.close();
                mostrarErrorReceptorCfdi(message);
                return;
            }
            const data = result.response.data || {};
            const invoice = data.documento || {};
            Swal.close();
            $('#modalEmisionCfdiContado').modal('hide');
            if (data.aviso) {
                alertMensaje('warning', 'CFDI timbrado', data.aviso);
            } else {
                alertToast(`CFDI timbrado${invoice.UUID ? `: ${invoice.UUID}` : ''}`, 'success', 6000);
            }
            tablaContados.ajax.reload(null, false);
        },
        error: function (jqXHR, textStatus, errorThrown) {
            Swal.close();
            const message = textStatus === 'timeout'
                ? 'El timbrado tardó demasiado. Verifica si se emitió el CFDI antes de volver a intentarlo.'
                : (jqXHR.responseJSON && jqXHR.responseJSON.response
                    ? (jqXHR.responseJSON.response.msj || 'No se pudo timbrar el CFDI.')
                    : 'No se pudo conectar con el servicio de facturación.');
            mostrarErrorReceptorCfdi(message);
        },
        complete: function () {
            Swal.close();
            bloquearAccionesReceptorCfdi(false);
        }
    });
}

function bloquearAccionesReceptorCfdi(blocked) {
    $('#guardarReceptorCfdi, #timbrarReceptorCfdi').prop('disabled', blocked);
}

function mostrarErrorReceptorCfdi(message) {
    $('#cfdiErrorReceptor').removeClass('d-none').text(message);
}

$(document).on('click', '.btn-descargar-cfdi', function (event) {
        event.preventDefault();
        event.stopPropagation();

        const button = $(this);
        const turnoId = Number(button.data('turno'));
        if (!Number.isInteger(turnoId) || turnoId <= 0) {
            alertToast('No se pudo identificar el turno', 'error', 4000);
            return;
        }

        button.prop('disabled', true);
        $.ajax({
            url: `${http}${servidor}/${appname}/api/facturacion_cfdi_api.php`,
            data: { api: 2, turno_id: turnoId },
            dataType: 'json',
            type: 'POST',
            success: function (result) {
                if (!result || !result.response || result.response.code !== 1) {
                    const message = result && result.response
                        ? (result.response.msj || 'No se pudieron consultar los CFDI del turno.')
                        : 'Respuesta inválida del servicio de facturación.';
                    alertMensaje('error', 'No se encontraron archivos CFDI', message);
                    return;
                }

                const documents = (result.response.data || []).filter(function (document) {
                    return document.ID_CFDI
                        && (document.ESTADO === 'timbrado' || document.ESTADO === 'cancelacion_solicitada');
                });
                if (!documents.length) {
                    alertToast('Este turno todavía no tiene un CFDI timbrado para descargar.', 'info', 5000);
                    return;
                }

                const documentButtons = documents.map(function (document) {
                    const documentId = Number(document.ID_CFDI);
                    const folio = escaparHtmlCfdi(document.FOLIO || '');
                    const stampDate = escaparHtmlCfdi(document.FECHA_REGISTRO || '');
                    return `<div class="d-flex justify-content-between align-items-center gap-2 border rounded p-2 mb-2">
                        <span>Folio ${folio} · Timbrado: ${stampDate}</span>
                        <div class="d-flex gap-1">
                            <button type="button" class="btn btn-sm btn-outline-primary btn-descargar-archivo-cfdi"
                                data-documento="${documentId}" data-formato="pdf">PDF</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary btn-descargar-archivo-cfdi"
                                data-documento="${documentId}" data-formato="xml">XML</button>
                        </div>
                    </div>`;
                }).join('');

                Swal.fire({
                    title: 'Archivos del CFDI',
                    html: documentButtons,
                    showConfirmButton: false,
                    showCloseButton: true
                });
            },
            error: function (jqXHR, textStatus, errorThrown) {
                alertErrorAJAX(jqXHR, textStatus, errorThrown);
            },
            complete: function () {
                button.prop('disabled', false);
            }
        });
});

$(document).on('click', '.btn-descargar-archivo-cfdi', function (event) {
        event.preventDefault();

        const documentId = Number($(this).data('documento'));
        const format = $(this).data('formato');
        if (!Number.isInteger(documentId) || documentId <= 0 || !['pdf', 'xml'].includes(format)) {
            alertToast('No se pudo identificar el archivo solicitado.', 'error', 4000);
            return;
        }

        const form = document.createElement('form');
        form.method = 'POST';
        form.action = `${http}${servidor}/${appname}/api/facturacion_cfdi_api.php`;
        form.target = '_blank';
        [
            ['api', 3],
            ['documento_id', documentId],
            ['formato', format]
        ].forEach(function (field) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = field[0];
            input.value = field[1];
            form.appendChild(input);
        });

        document.body.appendChild(form);
        form.submit();
        form.remove();
});

function escaparHtmlCfdi(value) {
    return String(value).replace(/[&<>"']/g, function (character) {
        return {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        }[character];
    });
}

function cancelarCfdiTurno(turnoId) {
    $.ajax({
        url: `${http}${servidor}/${appname}/api/facturacion_cfdi_api.php`,
        data: { api: 2, turno_id: turnoId },
        dataType: 'json',
        type: 'POST',
        success: function (result) {
            if (!result || !result.response || result.response.code !== 1) {
                alertMensaje('error', 'No se pudo cancelar el CFDI', 'No se pudo consultar el CFDI vigente del turno.');
                return;
            }

            const documents = result.response.data || [];
            const cfdiDocument = documents.find(function (item) {
                return item.ESTADO === 'timbrado';
            });
            if (!cfdiDocument) {
                const pendingDocument = documents.find(function (item) {
                    return item.ESTADO === 'cancelacion_solicitada';
                });
                if (pendingDocument) {
                    verificarCancelacionCfdi(pendingDocument.ID_CFDI);
                } else {
                    alertToast('No hay un CFDI vigente que se pueda cancelar.', 'warning', 5000);
                    tablaContados.ajax.reload(null, false);
                }
                return;
            }

            Swal.fire({
                title: 'Cancelar CFDI ante el SAT',
                text: 'Selecciona el motivo fiscal. La cancelación puede quedar pendiente de aceptación.',
                icon: 'warning',
                html: `<select id="motivo-cancelacion-cfdi" class="form-select">
                    <option value="">Selecciona el motivo</option>
                    <option value="01">01 - CFDI emitido con errores con relación</option>
                    <option value="02">02 - CFDI emitido con errores sin relación</option>
                    <option value="03">03 - No se llevó a cabo la operación</option>
                    <option value="04">04 - Operación nominativa relacionada en factura global</option>
                </select>
                <input id="uuid-sustituto-cfdi" class="form-control mt-3"
                    placeholder="UUID del CFDI sustituto (requerido para motivo 01)" style="display:none">`,
                showCancelButton: true,
                confirmButtonText: 'Solicitar cancelación',
                cancelButtonText: 'Volver',
                showLoaderOnConfirm: true,
                allowOutsideClick: function () {
                    return !Swal.isLoading();
                },
                didOpen: function () {
                    const motiveSelect = document.getElementById('motivo-cancelacion-cfdi');
                    const replacementUuid = document.getElementById('uuid-sustituto-cfdi');
                    motiveSelect.addEventListener('change', function () {
                        replacementUuid.style.display = motiveSelect.value === '01' ? '' : 'none';
                    });
                },
                preConfirm: function () {
                    const motive = document.getElementById('motivo-cancelacion-cfdi').value;
                    const replacementUuid = document.getElementById('uuid-sustituto-cfdi').value.trim();
                    if (!motive) {
                        Swal.showValidationMessage('Selecciona el motivo de cancelación.');
                        return false;
                    }
                    if (motive === '01' && !/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(replacementUuid)) {
                        Swal.showValidationMessage('Ingresa un UUID sustituto válido para el motivo 01.');
                        return false;
                    }
                    return $.ajax({
                        url: `${http}${servidor}/${appname}/api/facturacion_cfdi_api.php`,
                        data: {
                            api: 4,
                            documento_id: cfdiDocument.ID_CFDI,
                            motivo: motive,
                            uuid_sustituto: replacementUuid
                        },
                        dataType: 'json',
                        type: 'POST',
                        timeout: 35000
                    }).then(function (cancelResult) {
                        if (!cancelResult || !cancelResult.response || cancelResult.response.code !== 1) {
                            const message = cancelResult && cancelResult.response
                                ? (cancelResult.response.msj || 'El PAC no confirmó la solicitud de cancelación.')
                                : 'Respuesta inválida del servicio de facturación.';
                            Swal.showValidationMessage(message);
                            return false;
                        }
                        return cancelResult.response.data || {};
                    }, function (jqXHR, textStatus) {
                        const message = textStatus === 'timeout'
                            ? 'La solicitud tardó demasiado. Verifica el estado del CFDI antes de volver a intentarlo.'
                            : (jqXHR.responseJSON && jqXHR.responseJSON.response
                                ? (jqXHR.responseJSON.response.msj || 'No se pudo completar la solicitud de cancelación.')
                                : 'No se pudo conectar con el servicio de facturación.');
                        Swal.showValidationMessage(message);
                        return false;
                    });
                }
            }).then(function (confirmation) {
                if (!confirmation.isConfirmed || !confirmation.value) {
                    return;
                }

                const cancellation = confirmation.value;
                if (cancellation.estado === 'cancelado') {
                    alertToast(
                        cancellation.aviso || 'El CFDI fue cancelado ante el SAT.',
                        cancellation.aviso ? 'warning' : 'success',
                        6000
                    );
                } else {
                    alertToast(
                        cancellation.aviso || 'La solicitud se envió y está pendiente de aceptación.',
                        'info',
                        6000
                    );
                }
                tablaContados.ajax.reload(null, false);
            });
        },
        error: function (jqXHR, textStatus, errorThrown) {
            alertErrorAJAX(jqXHR, textStatus, errorThrown);
        }
    });
}

function verificarCancelacionCfdi(documentId) {
    $.ajax({
        url: `${http}${servidor}/${appname}/api/facturacion_cfdi_api.php`,
        data: { api: 4, documento_id: documentId },
        dataType: 'json',
        type: 'POST',
        timeout: 35000,
        success: function (result) {
            if (!result || !result.response || result.response.code !== 1) {
                const message = result && result.response
                    ? (result.response.msj || 'No se pudo consultar el estado de cancelación.')
                    : 'Respuesta inválida del servicio de facturación.';
                alertMensaje('error', 'No se verificó la cancelación', message);
                return;
            }

            const cancellation = result.response.data || {};
            if (cancellation.estado === 'cancelado') {
                alertToast(
                    cancellation.aviso || 'La cancelación del CFDI fue confirmada por Facturama.',
                    cancellation.aviso ? 'warning' : 'success',
                    6000
                );
            } else {
                alertToast('La cancelación del CFDI sigue pendiente de respuesta del SAT.', 'info', 6000);
            }
            tablaContados.ajax.reload(null, false);
        },
        error: function (jqXHR, textStatus, errorThrown) {
            alertErrorAJAX(jqXHR, textStatus, errorThrown);
        }
    });
}
