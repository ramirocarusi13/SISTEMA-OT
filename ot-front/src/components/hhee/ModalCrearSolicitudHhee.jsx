// Alta/edición de una solicitud de HHEE (formulario papel FO-008-RRH):
// cabecera + tabla editable de empleados. Reusable para crear (solicitud=null)
// o editar un borrador propio (solicitud=objeto ya cargado, ver flags.puede_editar
// en components/hhee/ModalDetalleSolicitudHhee.jsx).
//
// Carga simplificada: por empleado solo se pide nombre, motivo, transporte y
// el horario previsto (desde/hasta). Las horas las calcula el backend a
// partir del horario (si "hasta" <= "desde" asume que el turno cruza la
// medianoche automáticamente; "hasta" == "desde" es inválido) — acá se
// espeja ese cálculo en vivo (Utils/hhee.js::calcularHoras) solo para
// mostrarle al usuario cuánto va a quedar, nunca se manda al servidor.
//
// Carga rápida (para no cargar el horario empleado por empleado):
// - "Mismo horario y motivo para todos": lo que se elige ahí completa al
//   instante las filas que no lo tengan, lo heredan las filas nuevas y los
//   empleados que se suman desde la nómina; "Aplicar a todas" pisa toda la tabla.
//   Atajos "+1 h ... +4 h" para el "hasta".
// - "Agregar empleado" copia motivo y horario de la fila anterior.
// - "Agregar desde nómina" (components/hhee/ModalNominaHhee.jsx) suma de una
//   vez a todos los empleados tildados de un sector.
// - "Copiar de una solicitud anterior" (o "Repetir solicitud" desde el
//   detalle, prop `plantilla`): mismo personal, motivos y horarios; solo se
//   elige la fecha.
// El motivo es un desplegable fijo (catalogos.motivos); con "Otros" las
// observaciones pasan a ser obligatorias (catalogos.motivos_requieren_observacion).
//
// Varios días ("desde/hasta"): solo al crear. Se elige un rango y los días de
// la semana y el backend genera una solicitud por día con este mismo personal,
// motivo y horario, todas en una misma planificación (ver
// ordenes-sar/app/Support/HheeFlujo.php::planificar()). Después se pueden
// enviar/firmar/anular todos los días juntos desde el detalle.
import React, { useEffect, useId, useMemo, useRef, useState } from 'react';
import { Modal, DatePicker, Select, Input, Switch, TimePicker, Button, AutoComplete, Tooltip, Radio, Checkbox, message } from 'antd';
import { PlusOutlined, DeleteOutlined, UserOutlined, TeamOutlined, IdcardOutlined, CopyOutlined, ExclamationCircleFilled } from '@ant-design/icons';
import moment from 'moment';
import { crearSolicitudHhee, actualizarSolicitudHhee, fetchNominaHhee, planificarHhee, fetchSolicitudesHhee, fetchSolicitudHhee } from '../../Utils/hheeApi';
import {
    calcularHoras,
    cruzaMedianocheHhee,
    formatearHoras,
    horaCorta,
    fechasPlanificadasHhee,
    fechaCortaConDia,
    sumarHorasHhee,
    DIAS_SEMANA_HHEE,
    SECTORES_HHEE_FALLBACK,
    MOTIVOS_HHEE_FALLBACK,
    MOTIVOS_CON_OBSERVACION_FALLBACK,
} from '../../Utils/hhee';
import ModalNominaHhee from './ModalNominaHhee';

const { TextArea } = Input;
const { RangePicker } = DatePicker;

const DIAS_HABILES = [1, 2, 3, 4, 5];
// Cuántas fechas se listan en la vista previa antes de resumir con "y N más".
const FECHAS_VISTA_PREVIA = 12;

let contadorFilas = 0;
const nuevaFilaVacia = () => ({
    key: `nueva-${Date.now()}-${contadorFilas++}`,
    id: null,
    legajo: null,
    nombre: '',
    user_id: null,
    motivo: null,
    necesita_transporte: false,
    localidad: '',
    hora_desde: null,
    hora_hasta: null,
});

const filaDesdeDetalle = (detalle) => ({
    key: `existente-${detalle.id}`,
    id: detalle.id,
    legajo: detalle.legajo || null,
    nombre: detalle.nombre || '',
    user_id: detalle.user_id || null,
    motivo: detalle.motivo || null,
    necesita_transporte: !!detalle.necesita_transporte,
    localidad: detalle.localidad || '',
    hora_desde: detalle.hora_desde ? moment(horaCorta(detalle.hora_desde), 'HH:mm') : null,
    hora_hasta: detalle.hora_hasta ? moment(horaCorta(detalle.hora_hasta), 'HH:mm') : null,
});

// Fila nueva a partir de un renglón de otra solicitud ("Repetir" / "Copiar de
// una anterior"): mismo empleado, motivo, transporte y horario, sin id.
const filaDesdePlantilla = (detalle) => ({
    ...filaDesdeDetalle(detalle),
    key: `copia-${detalle.id}-${Date.now()}-${contadorFilas++}`,
    id: null,
});

// Una fila "en blanco" (la que arranca por defecto) se descarta al sumar
// empleados desde la nómina, para no dejar una fila vacía arriba.
const filaEnBlanco = (fila) => !fila.nombre.trim() && !fila.motivo && !fila.hora_desde && !fila.hora_hasta;

// Atajos para el "hasta" del horario común: desde + N horas.
const ATAJOS_HORAS = [1, 2, 3, 4];

const usuarioLogueadoId = () => {
    try {
        return JSON.parse(localStorage.getItem('user') || 'null')?.id ?? null;
    } catch {
        return null;
    }
};

const ModalCrearSolicitudHhee = ({
    open,
    onClose,
    solicitud,
    plantilla = null,
    sectores = SECTORES_HHEE_FALLBACK,
    motivos = MOTIVOS_HHEE_FALLBACK,
    motivosConObservacion = MOTIVOS_CON_OBSERVACION_FALLBACK,
    usuarios = [],
    maxHorasPorEmpleado = 12,
    maxDiasPlanificacion = 62,
    onSuccess,
}) => {
    const esEdicion = !!solicitud;
    const idObservaciones = useId();
    const observacionesRef = useRef(null);
    // El error de "observación obligatoria" se muestra recién después de
    // intentar guardar (no de entrada, al elegir "Otros").
    const [intentoGuardar, setIntentoGuardar] = useState(false);
    // "Copiar de una solicitud anterior": últimas solicitudes propias.
    const [anteriores, setAnteriores] = useState([]);
    const [copiandoId, setCopiandoId] = useState(null);
    const [fechaHhee, setFechaHhee] = useState(null);
    // 'unica' = una solicitud para un día; 'rango' = planificación desde/hasta.
    const [modoFechas, setModoFechas] = useState('unica');
    const [rango, setRango] = useState(null); // [desde, hasta] (moment)
    const [diasSemana, setDiasSemana] = useState(DIAS_HABILES);
    const [sector, setSector] = useState(null);
    const [turno, setTurno] = useState('');
    const [observaciones, setObservaciones] = useState('');
    const [filas, setFilas] = useState([nuevaFilaVacia()]);
    const [guardando, setGuardando] = useState(null); // null | 'borrador' | 'enviar'

    // Nómina (members del Tablero Asistencias + personal de oficina), para
    // "Agregar desde nómina" y las sugerencias del nombre.
    const [nomina, setNomina] = useState({ disponible: true, avisos: [], empleados: [] });
    const [nominaCargando, setNominaCargando] = useState(false);
    const [nominaOpen, setNominaOpen] = useState(false);

    // "Aplicar a todas las filas"
    const [masivoMotivo, setMasivoMotivo] = useState(null);
    const [masivoDesde, setMasivoDesde] = useState(null);
    const [masivoHasta, setMasivoHasta] = useState(null);

    useEffect(() => {
        if (!open) return undefined;
        let cancelado = false;
        setNominaCargando(true);
        fetchNominaHhee().then(({ ok, data }) => {
            if (cancelado) return;
            setNomina(ok && data
                ? { disponible: !!data.disponible, avisos: data.avisos || [], empleados: data.empleados || [] }
                : { disponible: false, avisos: [], empleados: [] });
            setNominaCargando(false);
        });
        return () => { cancelado = true; };
    }, [open]);

    // El departamento_id ya NO se elige a mano: el backend lo resuelve del
    // usuario logueado (ver ordenes-sar/app/Http/Controllers/SolicitudHheeController.php,
    // validarPayload() ya no acepta ese campo, se ignora si viaja). Lo único
    // que carga el solicitante es el sector del turno.
    const opcionesSector = sectores.length ? sectores : SECTORES_HHEE_FALLBACK;

    // Copia cabecera y empleados de otra solicitud (sin la fecha: es lo único
    // que cambia de un día a otro).
    const aplicarPlantilla = (origen) => {
        setSector(origen.sector && opcionesSector.includes(origen.sector) ? origen.sector : null);
        setTurno(origen.turno || '');
        setObservaciones(origen.observaciones || '');
        setFilas((origen.detalles || []).length > 0
            ? origen.detalles.map(filaDesdePlantilla)
            : [nuevaFilaVacia()]);
    };

    useEffect(() => {
        if (!open) return;

        setFechaHhee(null);
        if (solicitud) {
            setFechaHhee(solicitud.fecha_hhee ? moment(solicitud.fecha_hhee) : null);
            setSector(solicitud.sector || null);
            setTurno(solicitud.turno || '');
            setObservaciones(solicitud.observaciones || '');
            setFilas((solicitud.detalles || []).length > 0
                ? solicitud.detalles.map(filaDesdeDetalle)
                : [nuevaFilaVacia()]);
        } else if (plantilla) {
            aplicarPlantilla(plantilla);
        } else {
            setSector(null);
            setTurno('');
            setObservaciones('');
            setFilas([nuevaFilaVacia()]);
        }
        setIntentoGuardar(false);
        setCopiandoId(null);
        setModoFechas('unica');
        setRango(null);
        setDiasSemana(DIAS_HABILES);
        setMasivoMotivo(null);
        setMasivoDesde(null);
        setMasivoHasta(null);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, solicitud, plantilla]);

    // Últimas solicitudes propias para "Copiar de una solicitud anterior"
    // (solo al crear y sin plantilla: con "Repetir" ya viene todo cargado).
    useEffect(() => {
        if (!open || esEdicion || plantilla) return undefined;
        const usuarioId = usuarioLogueadoId();
        if (!usuarioId) return undefined;
        let cancelado = false;
        fetchSolicitudesHhee({ solicitante_id: usuarioId, per_page: 15 }).then(({ ok, data }) => {
            if (!cancelado) setAnteriores(ok ? (data?.data || []) : []);
        });
        return () => { cancelado = true; };
    }, [open, esEdicion, plantilla]);

    const copiarDeAnterior = async (id) => {
        setCopiandoId(id);
        const { ok, data, error } = await fetchSolicitudHhee(id);
        if (!ok || !data) {
            setCopiandoId(null);
            message.error(error || 'No se pudo cargar la solicitud a copiar.');
            return;
        }
        aplicarPlantilla(data);
        message.success(`Copiados ${(data.detalles || []).length} empleados de la solicitud N° ${id}. Elegí la fecha y revisá.`);
    };

    const esRango = !esEdicion && modoFechas === 'rango';
    const fechasRango = useMemo(
        () => (esRango ? fechasPlanificadasHhee(rango?.[0], rango?.[1], diasSemana, maxDiasPlanificacion) : []),
        [esRango, rango, diasSemana, maxDiasPlanificacion]
    );

    const actualizarFila = (key, campo, valor) => {
        setFilas((prev) => prev.map((fila) => (fila.key === key ? { ...fila, [campo]: valor } : fila)));
    };

    // El nombre y su vínculo (user_id del sistema o legajo de la nómina) se
    // actualizan siempre juntos: al elegir de la lista quedan ligados; al
    // tipear libre (o cambiar el texto de uno ya vinculado) se desvincula.
    const actualizarNombreFila = (key, nombre, userId, legajo) => {
        setFilas((prev) => prev.map((fila) => (fila.key === key ? { ...fila, nombre, user_id: userId, legajo } : fila)));
    };

    // Sugerencias del nombre: nómina (Tablero + oficina, con su usuario del
    // sistema si lo tiene) + usuarios del sistema que no estén en ella. Si
    // todo viene vacío, el campo sigue siendo texto libre.
    const opcionesEmpleados = useMemo(() => {
        const deNomina = nomina.empleados.map((e, i) => ({
            key: `n-${e.legajo || e.user_id || i}-${e.nombre}`,
            value: e.nombre,
            label: (
                <span>
                    {e.nombre}
                    <span className="hhee-opcion-meta"> · {e.legajo ? `Leg. ${e.legajo} · ` : ''}{e.departamento}</span>
                </span>
            ),
            legajo: e.legajo || null,
            id: e.user_id || null,
        }));
        const nombresNomina = new Set(nomina.empleados.map((e) => e.nombre.toLowerCase()));
        const usuariosNomina = new Set(nomina.empleados.map((e) => e.user_id).filter(Boolean));
        const deUsuarios = usuarios
            .filter((u) => !usuariosNomina.has(u.id) && !nombresNomina.has((u.name || '').toLowerCase()))
            .map((u) => ({ key: `u-${u.id}`, value: u.name, label: u.name, id: u.id, legajo: null }));
        return [...deNomina, ...deUsuarios];
    }, [nomina.empleados, usuarios]);

    // La fila nueva hereda motivo y horario: del "mismo horario para todos" si
    // está completo, si no de la última fila. Así se carga solo el nombre.
    const agregarFila = () => setFilas((prev) => {
        const ultima = prev[prev.length - 1];
        return [...prev, {
            ...nuevaFilaVacia(),
            motivo: masivoMotivo || ultima?.motivo || null,
            hora_desde: masivoDesde || ultima?.hora_desde || null,
            hora_hasta: masivoHasta || ultima?.hora_hasta || null,
        }];
    });

    // Los empleados que llegan de la nómina sin motivo/horario toman los del
    // "mismo horario para todos".
    const agregarDesdeNomina = (nuevas) => {
        const completadas = nuevas.map((fila) => ({
            ...fila,
            motivo: fila.motivo || masivoMotivo || null,
            hora_desde: fila.hora_desde || masivoDesde || null,
            hora_hasta: fila.hora_hasta || masivoHasta || null,
        }));
        setFilas((prev) => [...prev.filter((fila) => !filaEnBlanco(fila)), ...completadas]);
    };

    // "Mismo horario y motivo para todos": al elegir un valor se completa al
    // instante en las filas que todavía no lo tienen (no pisa lo ya cargado;
    // para eso está "Aplicar a todas").
    const completarVacias = (campo, valor) => {
        if (!valor) return;
        setFilas((prev) => prev.map((fila) => (fila[campo] ? fila : { ...fila, [campo]: valor })));
    };
    const cambiarMasivoMotivo = (valor) => { setMasivoMotivo(valor); completarVacias('motivo', valor); };
    const cambiarMasivoDesde = (valor) => { setMasivoDesde(valor); completarVacias('hora_desde', valor); };
    const cambiarMasivoHasta = (valor) => { setMasivoHasta(valor); completarVacias('hora_hasta', valor); };
    const atajoHasta = (horas) => {
        if (!masivoDesde) {
            message.info('Elegí primero el "desde".');
            return;
        }
        cambiarMasivoHasta(sumarHorasHhee(masivoDesde, horas));
    };

    // Pisa en TODAS las filas lo que se haya completado (motivo y/o horario).
    // Lo que quede vacío no se toca.
    const aplicarATodas = () => {
        if (!masivoMotivo && !masivoDesde && !masivoHasta) {
            message.info('Completá el motivo y/o el horario a aplicar.');
            return;
        }
        setFilas((prev) => prev.map((fila) => ({
            ...fila,
            ...(masivoMotivo ? { motivo: masivoMotivo } : {}),
            ...(masivoDesde ? { hora_desde: masivoDesde } : {}),
            ...(masivoHasta ? { hora_hasta: masivoHasta } : {}),
        })));
        message.success(`Aplicado a ${filas.length} fila${filas.length === 1 ? '' : 's'}.`);
    };
    const quitarFila = (key) => setFilas((prev) => (prev.length > 1 ? prev.filter((fila) => fila.key !== key) : prev));

    const horasDeFila = (fila) => calcularHoras(
        fila.hora_desde ? fila.hora_desde.format('HH:mm') : null,
        fila.hora_hasta ? fila.hora_hasta.format('HH:mm') : null
    );

    // Motivo "Otros" (o el que configure el backend) -> observaciones obligatorias.
    const motivosQueExigen = [...new Set(filas.map((f) => f.motivo).filter((m) => motivosConObservacion.includes(m)))];
    const observacionObligatoria = motivosQueExigen.length > 0;
    const faltaObservacion = observacionObligatoria && !observaciones.trim();
    const mostrarErrorObservacion = intentoGuardar && faltaObservacion;

    const validar = () => {
        if (esRango) {
            if (!rango?.[0] || !rango?.[1]) return 'Indicá el rango de fechas (desde y hasta).';
            if (!diasSemana.length) return 'Elegí al menos un día de la semana.';
            if (fechasRango.length === 0) return 'Ningún día del rango coincide con los días de la semana elegidos.';
            if (fechasRango.length > maxDiasPlanificacion) return `El rango genera más de ${maxDiasPlanificacion} días. Achicá el rango.`;
        } else if (!fechaHhee) {
            return 'Debe indicar la fecha de la solicitud.';
        }
        if (!sector) return 'Debe seleccionar un sector.';
        if (filas.length === 0) return 'Debe agregar al menos un empleado.';
        if (faltaObservacion) return `Con el motivo "${motivosQueExigen.join('" / "')}" las observaciones son obligatorias: explicá el motivo.`;

        for (let i = 0; i < filas.length; i += 1) {
            const fila = filas[i];
            const numero = i + 1;
            if (!fila.nombre.trim()) return `Fila ${numero}: falta el nombre del empleado.`;
            if (!fila.motivo) return `Fila ${numero}: falta el motivo.`;
            if (!motivos.includes(fila.motivo)) return `Fila ${numero}: elegí un motivo de la lista.`;
            if (fila.necesita_transporte && !fila.localidad.trim()) return `Fila ${numero}: falta la localidad para el transporte.`;
            if (!fila.hora_desde || !fila.hora_hasta) return `Fila ${numero}: falta el horario previsto.`;

            const horas = horasDeFila(fila);
            if (horas === null) return `Fila ${numero}: la hora de inicio y la de fin no pueden ser iguales.`;
            if (horas > maxHorasPorEmpleado) return `Fila ${numero}: supera el tope de ${maxHorasPorEmpleado} h por empleado.`;
        }

        return null;
    };

    const construirPayload = (enviar) => ({
        ...(esRango
            ? {
                fecha_desde: rango[0].format('YYYY-MM-DD'),
                fecha_hasta: rango[1].format('YYYY-MM-DD'),
                dias_semana: diasSemana,
            }
            : { fecha_hhee: fechaHhee.format('YYYY-MM-DD') }),
        sector,
        turno: turno || null,
        observaciones: observaciones || null,
        enviar,
        detalles: filas.map((fila) => ({
            legajo: fila.legajo || null,
            nombre: fila.nombre.trim(),
            user_id: fila.user_id || null,
            motivo: fila.motivo,
            necesita_transporte: !!fila.necesita_transporte,
            localidad: fila.necesita_transporte ? fila.localidad.trim() : null,
            hora_desde: fila.hora_desde.format('HH:mm'),
            hora_hasta: fila.hora_hasta.format('HH:mm'),
        })),
    });

    const enviarFormulario = async (enviar) => {
        setIntentoGuardar(true);
        const errorValidacion = validar();
        if (errorValidacion) {
            message.error(errorValidacion);
            // Llevar el foco al campo que falta, así se lee su error.
            if (faltaObservacion && sector && fechaOk()) observacionesRef.current?.focus();
            return;
        }

        setGuardando(enviar ? 'enviar' : 'borrador');
        const payload = construirPayload(enviar);
        const resultado = esEdicion
            ? await actualizarSolicitudHhee(solicitud.id, payload)
            : esRango
                ? await planificarHhee(payload)
                : await crearSolicitudHhee(payload);
        setGuardando(null);

        if (resultado.ok) {
            if (esRango) {
                const total = resultado.data?.total ?? fechasRango.length;
                message.success(enviar
                    ? `Se enviaron a aprobación ${total} solicitudes (una por día).`
                    : `Se guardaron ${total} borradores (uno por día).`);
            } else {
                message.success(enviar ? 'Solicitud enviada a aprobación.' : 'Borrador guardado.');
            }
            window.dispatchEvent(new Event('hhee:actualizado'));
            onSuccess?.(resultado.data);
            onClose();
        } else {
            message.error(resultado.error || 'No se pudo guardar la solicitud.');
        }
    };

    const fechaOk = () => (esRango ? !!(rango?.[0] && rango?.[1]) : !!fechaHhee);

    const confirmarEnvio = () => {
        // Validar antes de pedir confirmación (si falta algo, no tiene sentido
        // preguntar "¿Confirma el envío?").
        const errorValidacion = validar();
        if (errorValidacion) {
            enviarFormulario(true);
            return;
        }
        Modal.confirm({
            title: 'Enviar a aprobación',
            content: esRango
                ? `Se van a crear y enviar ${fechasRango.length} solicitudes, una por día. Una vez enviadas no se podrán editar. ¿Confirma el envío?`
                : 'Una vez enviada, la solicitud no se podrá editar. ¿Confirma el envío?',
            okText: 'Sí, enviar',
            cancelText: 'Cancelar',
            onOk: () => enviarFormulario(true),
        });
    };

    const totalGeneral = filas.reduce((acc, fila) => acc + (horasDeFila(fila) || 0), 0);

    // El modal solo se cierra con la X o "Cancelar" (nunca con click afuera ni
    // Esc), y si ya hay algo cargado pide confirmación: al cerrar se pierde
    // todo lo que no se guardó.
    const hayDatosCargados = !!(
        fechaHhee || rango || sector || turno.trim() || observaciones.trim()
        || filas.some((fila) => !filaEnBlanco(fila))
    );

    const cerrar = () => {
        if (guardando !== null) return;
        if (!hayDatosCargados) {
            onClose();
            return;
        }
        Modal.confirm({
            title: esEdicion ? '¿Descartar los cambios?' : '¿Descartar la solicitud?',
            content: 'Lo que cargaste no está guardado y se va a perder.',
            okText: 'Sí, descartar',
            okButtonProps: { danger: true },
            cancelText: 'Seguir cargando',
            onOk: onClose,
        });
    };

    return (
        <Modal
            title={esEdicion
                ? `Editar solicitud N° ${solicitud.id}`
                : plantilla ? `Nueva solicitud (copia de la N° ${plantilla.id})` : 'Nueva solicitud de horas extras'}
            open={open}
            onCancel={cerrar}
            maskClosable={false}
            keyboard={false}
            footer={null}
            width={1080}
            destroyOnClose
        >
            <div className="hhee-card">
            {!esEdicion && !plantilla && anteriores.length > 0 && (
                <div className="hhee-copiar-anterior">
                    <label className="form-label" htmlFor="hhee-copiar-anterior">
                        <CopyOutlined /> Copiar de una solicitud anterior
                    </label>
                    <Select
                        id="hhee-copiar-anterior"
                        placeholder="Mismo personal, motivos y horarios — solo cambiás la fecha"
                        value={copiandoId}
                        onChange={copiarDeAnterior}
                        options={anteriores.map((s) => ({
                            value: s.id,
                            label: `N° ${s.id} · ${moment(s.fecha_hhee).format('DD/MM/YYYY')} · ${s.sector || 'Sin sector'} · ${s.total_empleados ?? '?'} empleado${s.total_empleados === 1 ? '' : 's'}`,
                        }))}
                        style={{ width: '100%' }}
                    />
                </div>
            )}
            {!esEdicion && (
                <div className="hhee-modo-fechas">
                    <Radio.Group
                        value={modoFechas}
                        onChange={(e) => setModoFechas(e.target.value)}
                        optionType="button"
                        buttonStyle="solid"
                        options={[
                            { value: 'unica', label: 'Un día' },
                            { value: 'rango', label: 'Varios días (desde / hasta)' },
                        ]}
                        aria-label="Cantidad de días"
                    />
                </div>
            )}
            <div className="hhee-form-grid">
                {esRango ? (
                    <div className="form-field">
                        <label className="form-label" htmlFor="hhee-rango">Desde / hasta</label>
                        <RangePicker
                            id="hhee-rango"
                            value={rango}
                            onChange={setRango}
                            format="DD/MM/YYYY"
                            placeholder={['Desde', 'Hasta']}
                            style={{ width: '100%' }}
                        />
                    </div>
                ) : (
                    <div className="form-field">
                        <label className="form-label" htmlFor="hhee-fecha">Fecha prevista</label>
                        <DatePicker
                            id="hhee-fecha"
                            value={fechaHhee}
                            onChange={setFechaHhee}
                            format="DD/MM/YYYY"
                            style={{ width: '100%' }}
                        />
                    </div>
                )}

                <div className="form-field">
                    <label className="form-label" htmlFor="hhee-sector">Sector</label>
                    <Select
                        id="hhee-sector"
                        placeholder="Seleccione un sector"
                        value={sector}
                        onChange={setSector}
                        options={opcionesSector.map((s) => ({ value: s, label: s }))}
                        style={{ width: '100%' }}
                    />
                </div>

                <div className="form-field">
                    <label className="form-label" htmlFor="hhee-turno">Turno</label>
                    <Input
                        id="hhee-turno"
                        value={turno}
                        onChange={(e) => setTurno(e.target.value)}
                        placeholder="Ej.: Mañana, Tarde, Noche"
                        maxLength={50}
                    />
                </div>
            </div>

            {esRango && (
                <div className="hhee-planificacion-dias">
                    <div className="form-field">
                        <span className="form-label">Días de la semana</span>
                        <Checkbox.Group
                            options={DIAS_SEMANA_HHEE}
                            value={diasSemana}
                            onChange={(valores) => setDiasSemana([...valores].sort((a, b) => a - b))}
                        />
                    </div>
                    {fechasRango.length > 0 && (
                    <div className={`hhee-planificacion-preview${fechasRango.length > maxDiasPlanificacion ? ' hhee-planificacion-preview--error' : ''}`}>
                        {fechasRango.length > maxDiasPlanificacion ? (
                            `El rango genera más de ${maxDiasPlanificacion} días (el máximo por planificación). Achicá el rango.`
                        ) : (
                            <>
                                <strong>
                                    {fechasRango.length} día{fechasRango.length === 1 ? '' : 's'}:
                                </strong>{' '}
                                {fechasRango.slice(0, FECHAS_VISTA_PREVIA).map(fechaCortaConDia).join(' · ')}
                                {fechasRango.length > FECHAS_VISTA_PREVIA && ` · y ${fechasRango.length - FECHAS_VISTA_PREVIA} más`}
                            </>
                        )}
                    </div>
                    )}
                </div>
            )}

            <div className="form-field" style={{ marginTop: 12 }}>
                <label className="form-label" htmlFor="hhee-observaciones">
                    Observaciones
                    {observacionObligatoria && (
                        <>
                            {' '}<span aria-hidden="true" className="hhee-requerido">*</span>
                            <span className="hhee-requerido-nota"> (obligatoria por el motivo “{motivosQueExigen.join('” / “')}”)</span>
                        </>
                    )}
                </label>
                <TextArea
                    id="hhee-observaciones"
                    ref={observacionesRef}
                    rows={2}
                    maxLength={1000}
                    value={observaciones}
                    onChange={(e) => setObservaciones(e.target.value)}
                    required={observacionObligatoria}
                    aria-required={observacionObligatoria}
                    aria-invalid={mostrarErrorObservacion}
                    // El mensaje de error se vincula solo mientras se muestra.
                    aria-describedby={mostrarErrorObservacion ? idObservaciones : undefined}
                    status={mostrarErrorObservacion ? 'error' : undefined}
                    placeholder={observacionObligatoria
                        ? 'Explicá el motivo de las horas extras'
                        : 'Observaciones generales de la solicitud (opcional)'}
                />
                {mostrarErrorObservacion && (
                    <p id={idObservaciones} className="hhee-error-campo">
                        <ExclamationCircleFilled role="img" aria-label="Error" /> Con el motivo “{motivosQueExigen.join('” / “')}” tenés que explicar el motivo en las observaciones.
                    </p>
                )}
            </div>
            </div>

            <div className="hhee-card">
            <div className="hhee-empleados-header">
                <h3>Empleados</h3>
                <div className="hhee-empleados-acciones">
                    <span className="hhee-tope-nota">Tope: {maxHorasPorEmpleado} h por empleado</span>
                    <Button
                        type="primary"
                        ghost
                        icon={<TeamOutlined />}
                        onClick={() => setNominaOpen(true)}
                        loading={nominaCargando}
                    >
                        Agregar desde nómina
                    </Button>
                </div>
            </div>

            <div className="hhee-masivo" role="group" aria-labelledby="hhee-masivo-titulo">
                <span className="hhee-masivo-titulo" id="hhee-masivo-titulo">Mismo horario y motivo para todos</span>
                <Select
                    placeholder="Motivo"
                    value={masivoMotivo}
                    onChange={cambiarMasivoMotivo}
                    allowClear
                    options={motivos.map((m) => ({ value: m, label: m }))}
                    style={{ minWidth: 180 }}
                    aria-label="Motivo para todos"
                />
                <TimePicker placeholder="Desde" value={masivoDesde} onChange={cambiarMasivoDesde} format="HH:mm" minuteStep={5} aria-label="Desde para todos" />
                <TimePicker placeholder="Hasta" value={masivoHasta} onChange={cambiarMasivoHasta} format="HH:mm" minuteStep={5} aria-label="Hasta para todos" />
                <span className="hhee-atajos-horas" role="group" aria-label="Hasta = desde más">
                    {ATAJOS_HORAS.map((h) => (
                        <Button key={h} size="small" onClick={() => atajoHasta(h)} disabled={!masivoDesde}>+{h} h</Button>
                    ))}
                </span>
                <Tooltip title="Pisa el motivo y el horario de TODAS las filas, aunque ya tengan otro">
                    <Button onClick={aplicarATodas}>Aplicar a todas</Button>
                </Tooltip>
            </div>

            <div className="hhee-tabla-scroll">
                <table className="hhee-tabla-editable">
                    <thead>
                        <tr>
                            <th style={{ minWidth: 200 }}>Nombre</th>
                            <th style={{ minWidth: 200 }}>Motivo</th>
                            <th style={{ minWidth: 90 }}>Transporte</th>
                            <th style={{ minWidth: 160 }}>Localidad</th>
                            <th style={{ minWidth: 100 }}>Desde</th>
                            <th style={{ minWidth: 100 }}>Hasta</th>
                            <th style={{ minWidth: 150 }}>Horas</th>
                            <th style={{ minWidth: 50 }} />
                        </tr>
                    </thead>
                    <tbody>
                        {filas.map((fila) => {
                            const horas = horasDeFila(fila);
                            const rangoCargado = !!(fila.hora_desde && fila.hora_hasta);
                            const horasInvalidas = rangoCargado && horas === null;
                            const superaTope = horas !== null && horas > maxHorasPorEmpleado;
                            const cruzaMedianoche = rangoCargado && !horasInvalidas && cruzaMedianocheHhee(
                                fila.hora_desde.format('HH:mm'),
                                fila.hora_hasta.format('HH:mm')
                            );

                            return (
                                <tr key={fila.key}>
                                    <td>
                                        <AutoComplete
                                            value={fila.nombre}
                                            options={opcionesEmpleados}
                                            style={{ width: '100%' }}
                                            // Enter nunca pisa lo tipeado con una sugerencia: los operarios
                                            // que no estén en la nómina se cargan escribiendo el nombre libre.
                                            defaultActiveFirstOption={false}
                                            filterOption={(texto, option) => (option?.value || '').toLowerCase().includes(texto.toLowerCase())
                                                || (!!option?.legajo && String(option.legajo).includes(texto))}
                                            onSelect={(valor, opcion) => actualizarNombreFila(fila.key, valor, opcion?.id || null, opcion?.legajo || null)}
                                            onChange={(valor) => {
                                                // Si el texto cambió respecto del empleado elegido, se
                                                // desvincula (vuelve a ser texto libre, sin legajo ni usuario).
                                                // Se compara contra el estado más reciente (no el de este
                                                // render) para no deshacer un onSelect que corrió antes.
                                                setFilas((prev) => prev.map((f) => (f.key !== fila.key || f.nombre === valor
                                                    ? f
                                                    : { ...f, nombre: valor, user_id: null, legajo: null })));
                                            }}
                                        >
                                            <Input
                                                placeholder="Elegí de la lista o escribí el nombre"
                                                maxLength={150}
                                                suffix={fila.legajo ? (
                                                    <Tooltip title={`Nómina · legajo ${fila.legajo}`}>
                                                        <IdcardOutlined className="hhee-input-icono-vinculado" />
                                                    </Tooltip>
                                                ) : fila.user_id ? (
                                                    <Tooltip title="Vinculado a un usuario del sistema">
                                                        <UserOutlined className="hhee-input-icono-vinculado" />
                                                    </Tooltip>
                                                ) : null}
                                            />
                                        </AutoComplete>
                                    </td>
                                    <td>
                                        <Select
                                            value={fila.motivo}
                                            onChange={(valor) => actualizarFila(fila.key, 'motivo', valor)}
                                            placeholder="Motivo"
                                            options={motivos.map((m) => ({ value: m, label: m }))}
                                            status={fila.motivo && !motivos.includes(fila.motivo) ? 'error' : undefined}
                                            style={{ width: '100%' }}
                                        />
                                    </td>
                                    <td style={{ textAlign: 'center' }}>
                                        <Switch
                                            checked={fila.necesita_transporte}
                                            onChange={(checked) => actualizarFila(fila.key, 'necesita_transporte', checked)}
                                        />
                                    </td>
                                    <td>
                                        <Input
                                            value={fila.localidad}
                                            onChange={(e) => actualizarFila(fila.key, 'localidad', e.target.value)}
                                            disabled={!fila.necesita_transporte}
                                            placeholder={fila.necesita_transporte ? 'Localidad' : '—'}
                                            maxLength={150}
                                        />
                                    </td>
                                    <td>
                                        <TimePicker
                                            value={fila.hora_desde}
                                            onChange={(valor) => actualizarFila(fila.key, 'hora_desde', valor)}
                                            format="HH:mm"
                                            minuteStep={5}
                                            style={{ width: '100%' }}
                                        />
                                    </td>
                                    <td>
                                        <TimePicker
                                            value={fila.hora_hasta}
                                            onChange={(valor) => actualizarFila(fila.key, 'hora_hasta', valor)}
                                            format="HH:mm"
                                            minuteStep={5}
                                            style={{ width: '100%' }}
                                        />
                                    </td>
                                    <td className={(horasInvalidas || superaTope) ? 'hhee-total-mismatch' : 'hhee-total-ok'}>
                                        {horasInvalidas ? (
                                            'El desde y el hasta no pueden ser iguales'
                                        ) : horas !== null ? (
                                            <>
                                                {formatearHoras(horas)} h
                                                {cruzaMedianoche && ' (cruza medianoche)'}
                                                {superaTope && ' — supera el tope'}
                                            </>
                                        ) : '—'}
                                    </td>
                                    <td>
                                        <Button
                                            danger
                                            type="text"
                                            icon={<DeleteOutlined />}
                                            onClick={() => quitarFila(fila.key)}
                                            disabled={filas.length === 1}
                                        />
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            <Button type="dashed" icon={<PlusOutlined />} onClick={agregarFila} className="hhee-agregar-empleado">
                Agregar empleado
            </Button>

            <div className="hhee-total-general">
                <span>{filas.length} empleado{filas.length === 1 ? '' : 's'}</span>
                <strong>
                    {esRango && fechasRango.length > 0 && fechasRango.length <= maxDiasPlanificacion
                        ? `Total: ${formatearHoras(totalGeneral)} h por día · ${formatearHoras(totalGeneral * fechasRango.length)} h en ${fechasRango.length} días`
                        : `Total: ${formatearHoras(totalGeneral)} h`}
                </strong>
            </div>
            </div>

            <div className="modal-actions">
                <button type="button" className="secondary-action" onClick={cerrar}>
                    Cancelar
                </button>
                <button
                    type="button"
                    className="secondary-action"
                    onClick={() => enviarFormulario(false)}
                    disabled={guardando !== null}
                >
                    {guardando === 'borrador' ? 'Guardando...' : esRango ? 'Guardar borradores' : 'Guardar borrador'}
                </button>
                <button
                    type="button"
                    className="primary-action"
                    onClick={confirmarEnvio}
                    disabled={guardando !== null}
                >
                    {guardando === 'enviar' ? 'Enviando...' : 'Enviar a aprobación'}
                </button>
            </div>

            <ModalNominaHhee
                open={nominaOpen}
                onClose={() => setNominaOpen(false)}
                empleados={nomina.empleados}
                cargando={nominaCargando}
                disponible={nomina.disponible}
                avisos={nomina.avisos}
                sectorSugerido={sector}
                motivos={motivos}
                legajosCargados={filas.map((f) => f.legajo)}
                nombresCargados={filas.filter((f) => !f.legajo).map((f) => f.nombre)}
                maxHorasPorEmpleado={maxHorasPorEmpleado}
                motivoInicial={masivoMotivo || filas[filas.length - 1]?.motivo || null}
                desdeInicial={masivoDesde || filas[filas.length - 1]?.hora_desde || null}
                hastaInicial={masivoHasta || filas[filas.length - 1]?.hora_hasta || null}
                onAgregar={agregarDesdeNomina}
            />
        </Modal>
    );
};

export default ModalCrearSolicitudHhee;
