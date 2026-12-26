-- Lectura únicamente: ejecutar en la base de datos de desarrollo seleccionada.
-- No consulta datos de pacientes ni modifica objetos o registros.
SELECT
    ROUTINE_NAME,
    ROUTINE_TYPE,
    DATA_TYPE,
    ROUTINE_DEFINITION
FROM information_schema.ROUTINES
WHERE ROUTINE_SCHEMA = DATABASE()
  AND ROUTINE_NAME IN (
      'sp_tickets_g',
      'sp_tickets_b',
      'sp_cargos_turnos_b',
      'sp_servicios_b',
      'sp_laboratorio_medidas_b',
      'sp_catalogo_b',
      'sp_formas_pago_b',
      'sp_admn_pacientes_credito',
      'sp_admon_grupos_g'
  )
ORDER BY ROUTINE_NAME;

SELECT
    SPECIFIC_NAME AS ROUTINE_NAME,
    PARAMETER_MODE,
    PARAMETER_NAME,
    DTD_IDENTIFIER AS PARAMETER_TYPE,
    ORDINAL_POSITION
FROM information_schema.PARAMETERS
WHERE SPECIFIC_SCHEMA = DATABASE()
  AND SPECIFIC_NAME IN (
      'sp_tickets_g',
      'sp_tickets_b',
      'sp_cargos_turnos_b',
      'sp_servicios_b',
      'sp_laboratorio_medidas_b',
      'sp_catalogo_b',
      'sp_formas_pago_b',
      'sp_admn_pacientes_credito',
      'sp_admon_grupos_g'
  )
ORDER BY SPECIFIC_NAME, ORDINAL_POSITION;
