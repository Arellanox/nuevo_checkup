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

    alertMensajeConfirm({
        title: '¿Timbrar este CFDI?',
        text: 'Se enviarán al servicio de facturación los datos fiscales y cargos guardados en el ticket.',
        icon: 'warning',
        confirmButtonText: 'Timbrar CFDI'
    }, function () {
        button.prop('disabled', true);
        $.ajax({
            url: `${http}${servidor}/${appname}/api/facturacion_cfdi_api.php`,
            data: { api: 1, turno_id: turnoId },
            dataType: 'json',
            type: 'POST',
            success: function (result) {
                if (result && result.response && result.response.code === 1) {
                    const document = result.response.data.documento || {};
                    const warning = result.response.data.aviso;
                    if (warning) {
                        alertMensaje('warning', 'CFDI timbrado', warning);
                    } else {
                        alertToast(`CFDI timbrado${document.UUID ? `: ${document.UUID}` : ''}`, 'success', 6000);
                    }
                    tablaContados.ajax.reload(null, false);
                    return;
                }

                const message = result && result.response
                    ? (result.response.msj || 'No se pudo timbrar el CFDI.')
                    : 'Respuesta inválida del servicio de facturación.';
                alertMensaje('error', 'No se timbró el CFDI', message);
            },
            error: function (jqXHR, textStatus, errorThrown) {
                alertErrorAJAX(jqXHR, textStatus, errorThrown);
            },
            complete: function () {
                button.prop('disabled', false);
            }
        });
    });
});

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
