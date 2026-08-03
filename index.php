<?php
session_start();

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once "datos_conexion.php";

/*
 * Convierte contenido a texto seguro para mostrarlo en HTML.
 */
function escapar(?string $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, "UTF-8");
}

/*
 * Formatea una fecha y hora de MySQL para mostrarla al usuario.
 */
function formatearFechaHora(?string $valor): string
{
    if ($valor === null || $valor === "") {
        return "";
    }

    $fecha = strtotime($valor);
    return $fecha !== false ? date("d/m/Y H:i", $fecha) : $valor;
}

/*
 * Devuelve la clase de Bootstrap para un campo con error del servidor.
 */
function claseCampo(string $campo, array $errores): string
{
    return isset($errores[$campo]) ? " is-invalid" : "";
}

/*
 * Devuelve el mensaje de validación del servidor o uno predeterminado.
 */
function mensajeCampo(
    string $campo,
    array $errores,
    string $predeterminado
): string {
    return $errores[$campo] ?? $predeterminado;
}

/*
 * Generar un token CSRF para los formularios.
 */
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["csrf_token"];

/*
 * Recuperar mensajes y errores guardados antes de una redirección.
 */
$mensaje = $_SESSION["mensaje"] ?? null;
$erroresFormulario = $_SESSION["errores_formulario"] ?? [];
$datosFormulario = $_SESSION["datos_formulario"] ?? [];
$abrirModal = (bool) ($_SESSION["abrir_modal"] ?? false);
$modoModal = $_SESSION["modo_modal"] ?? "nuevo";

unset(
    $_SESSION["mensaje"],
    $_SESSION["errores_formulario"],
    $_SESSION["datos_formulario"],
    $_SESSION["abrir_modal"],
    $_SESSION["modo_modal"]
);

/*
 * Parámetros de búsqueda y paginación.
 */
$buscar = trim((string) ($_GET["buscar"] ?? ""));
$pagina = filter_input(INPUT_GET, "pagina", FILTER_VALIDATE_INT);
$pagina = $pagina !== false && $pagina !== null && $pagina > 0
    ? $pagina
    : 1;

$registrosPorPagina = 5;
$totalRegistros = 0;
$totalPaginas = 1;
$empleados = [];
$puestos = [];
$errorBaseDatos = false;
$db_conexion = null;

try {
    $db_conexion = new mysqli(
        $db_host,
        $db_usr,
        $db_pass,
        $db_nombre
    );

    $db_conexion->set_charset("utf8mb4");
    $db_conexion->query("SET time_zone = '-06:00'");

    /* Cargar los puestos para la lista desplegable. */
    $resultadoPuestos = $db_conexion->query(
        "SELECT id_puesto, puesto
         FROM puestos
         ORDER BY puesto"
    );

    while ($puesto = $resultadoPuestos->fetch_assoc()) {
        $puestos[] = $puesto;
    }

    $resultadoPuestos->free();

    /* Contar empleados, aplicando el término de búsqueda. */
    if ($buscar !== "") {
        $patron = "%" . $buscar . "%";
        $consultaTotal = $db_conexion->prepare(
            "SELECT COUNT(*)
             FROM empleados AS e
             INNER JOIN puestos AS p ON p.id_puesto = e.id_puesto
             WHERE e.codigo LIKE ?
                OR e.nombres LIKE ?
                OR e.apellidos LIKE ?
                OR p.puesto LIKE ?"
        );
        $consultaTotal->bind_param(
            "ssss",
            $patron,
            $patron,
            $patron,
            $patron
        );
    } else {
        $consultaTotal = $db_conexion->prepare(
            "SELECT COUNT(*) FROM empleados"
        );
    }

    $consultaTotal->execute();
    $consultaTotal->bind_result($totalRegistros);
    $consultaTotal->fetch();
    $consultaTotal->close();

    $totalPaginas = max(
        1,
        (int) ceil($totalRegistros / $registrosPorPagina)
    );

    if ($pagina > $totalPaginas) {
        $pagina = $totalPaginas;
    }

    $desplazamiento = ($pagina - 1) * $registrosPorPagina;

    /* Obtener únicamente los empleados de la página actual. */
    $sqlEmpleados =
        "SELECT
             e.id_empleado,
             e.codigo,
             e.nombres,
             e.apellidos,
             e.direccion,
             e.telefono,
             e.fecha_nacimiento,
             e.id_puesto,
             e.created_at,
             e.updated_at,
             p.puesto
         FROM empleados AS e
         INNER JOIN puestos AS p ON p.id_puesto = e.id_puesto";

    if ($buscar !== "") {
        $sqlEmpleados .=
            " WHERE e.codigo LIKE ?
                 OR e.nombres LIKE ?
                 OR e.apellidos LIKE ?
                 OR p.puesto LIKE ?";
    }

    $sqlEmpleados .=
        " ORDER BY e.id_empleado DESC
          LIMIT ? OFFSET ?";

    $consultaEmpleados = $db_conexion->prepare($sqlEmpleados);

    if ($buscar !== "") {
        $consultaEmpleados->bind_param(
            "ssssii",
            $patron,
            $patron,
            $patron,
            $patron,
            $registrosPorPagina,
            $desplazamiento
        );
    } else {
        $consultaEmpleados->bind_param(
            "ii",
            $registrosPorPagina,
            $desplazamiento
        );
    }

    $consultaEmpleados->execute();
    $resultadoEmpleados = $consultaEmpleados->get_result();

    while ($empleado = $resultadoEmpleados->fetch_assoc()) {
        $empleados[] = $empleado;
    }

    $resultadoEmpleados->free();
    $consultaEmpleados->close();
} catch (mysqli_sql_exception $error) {
    $errorBaseDatos = true;
} finally {
    if ($db_conexion instanceof mysqli) {
        $db_conexion->close();
    }
}

/* Valores que se restaurarán cuando PHP detecte errores. */
$valorId = (int) ($datosFormulario["txt_id"] ?? 0);
$valorCodigo = (string) ($datosFormulario["txt_codigo"] ?? "");
$valorNombres = (string) ($datosFormulario["txt_nombres"] ?? "");
$valorApellidos = (string) ($datosFormulario["txt_apellidos"] ?? "");
$valorDireccion = (string) ($datosFormulario["txt_direccion"] ?? "");
$valorTelefono = (string) ($datosFormulario["txt_telefono"] ?? "");
$valorFechaNacimiento = (string) ($datosFormulario["txt_fn"] ?? "");
$valorPuesto = (int) ($datosFormulario["drop_puesto"] ?? 0);

function urlPagina(int $numeroPagina, string $buscar): string
{
    $parametros = ["pagina" => $numeroPagina];

    if ($buscar !== "") {
        $parametros["buscar"] = $buscar;
    }

    return "?" . http_build_query($parametros);
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Gestión de empleados</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.0.2/dist/css/bootstrap.min.css"
        rel="stylesheet"
        integrity="sha384-EVSTQN3/azprG1Anm3QDgpJLIm9Nao0Yz1ztcQTwFspd3yD65VohhpuuCOmLASjC"
        crossorigin="anonymous"
    >

    <style>
        body {
            background-color: #f4f6f9;
        }

        .page-header {
            background-color: #ffffff;
            border-bottom: 1px solid #dee2e6;
        }

        .card {
            border: 0;
            box-shadow: 0 0.25rem 1rem rgba(0, 0, 0, 0.08);
        }

        .contenido-principal {
            max-width: 1320px;
        }

        .required::after {
            content: " *";
            color: #dc3545;
        }

        .table td,
        .table th {
            white-space: nowrap;
        }
    </style>
</head>
<body>

<header class="page-header py-4 mb-4">
    <div class="container contenido-principal">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
            <div>
                <h1 class="h3 mb-1">Gestión de empleados</h1>
            </div>

            <button
                type="button"
                id="btn_nuevo"
                class="btn btn-primary"
                <?= $errorBaseDatos ? "disabled" : "" ?>
            >
                Nuevo empleado
            </button>
        </div>
    </div>
</header>

<main class="container contenido-principal pb-5">

    <?php if ($mensaje !== null): ?>
        <div
            class="alert alert-<?= escapar($mensaje["tipo"]) ?> alert-dismissible fade show mb-4"
            role="alert"
        >
            <?= escapar($mensaje["texto"]) ?>
            <button
                type="button"
                class="btn-close"
                data-bs-dismiss="alert"
                aria-label="Cerrar"
            ></button>
        </div>
    <?php endif; ?>

    <?php if ($errorBaseDatos): ?>
        <div class="alert alert-danger" role="alert">
            No fue posible cargar la información. Verifique la conexión y confirme
            que primero ejecutó el archivo <strong>actualizar_base_datos.sql</strong>.
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-header bg-white py-3">
            <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-3">
                <div>
                    <h2 class="h5 mb-1">Listado de empleados</h2>
                    <span class="text-secondary small">
                        Total de registros: <?= (int) $totalRegistros ?>
                    </span>
                </div>

                <form method="get" action="index.php" class="d-flex gap-2">
                    <input
                        type="search"
                        name="buscar"
                        class="form-control"
                        value="<?= escapar($buscar) ?>"
                        placeholder=" "
                        aria-label="Buscar empleados"
                        style="min-width: 290px;"
                    >

                    <button type="submit" class="btn btn-outline-primary">
                        Buscar
                    </button>

                    <?php if ($buscar !== ""): ?>
                        <a href="index.php" class="btn btn-outline-secondary">
                            Limpiar
                        </a>
                    <?php endif; ?>
                </form>
            </div>
        </div>

        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-dark">
                        <tr>
                            <th scope="col">Código</th>
                            <th scope="col">Nombres</th>
                            <th scope="col">Apellidos</th>
                            <th scope="col">Dirección</th>
                            <th scope="col">Teléfono</th>
                            <th scope="col">Nacimiento</th>
                            <th scope="col">Puesto</th>
                            <th scope="col">Creado</th>
                            <th scope="col">Modificado</th>
                            <th scope="col" class="text-center">Acciones</th>
                        </tr>
                    </thead>
                    <tbody id="tbl_empleados">
                        <?php if (!empty($empleados)): ?>
                            <?php foreach ($empleados as $fila): ?>
                                <tr>
                                    <td><?= escapar($fila["codigo"]) ?></td>
                                    <td><?= escapar($fila["nombres"]) ?></td>
                                    <td><?= escapar($fila["apellidos"]) ?></td>
                                    <td><?= escapar($fila["direccion"]) ?></td>
                                    <td><?= escapar($fila["telefono"]) ?></td>
                                    <td><?= escapar($fila["fecha_nacimiento"]) ?></td>
                                    <td><?= escapar($fila["puesto"]) ?></td>
                                    <td><?= escapar(formatearFechaHora($fila["created_at"])) ?></td>
                                    <td><?= escapar(formatearFechaHora($fila["updated_at"])) ?></td>
                                    <td class="text-center">
                                        <div class="d-flex justify-content-center gap-2">
                                            <button
                                                type="button"
                                                class="btn btn-sm btn-outline-primary btn-editar"
                                                data-id="<?= (int) $fila["id_empleado"] ?>"
                                                data-id-puesto="<?= (int) $fila["id_puesto"] ?>"
                                                data-codigo="<?= escapar($fila["codigo"]) ?>"
                                                data-nombres="<?= escapar($fila["nombres"]) ?>"
                                                data-apellidos="<?= escapar($fila["apellidos"]) ?>"
                                                data-direccion="<?= escapar($fila["direccion"]) ?>"
                                                data-telefono="<?= escapar($fila["telefono"]) ?>"
                                                data-nacimiento="<?= escapar($fila["fecha_nacimiento"]) ?>"
                                            >
                                                Editar
                                            </button>

                                            <button
                                                type="button"
                                                class="btn btn-sm btn-outline-danger btn-eliminar-tabla"
                                                data-id="<?= (int) $fila["id_empleado"] ?>"
                                                data-nombre="<?= escapar($fila["nombres"] . " " . $fila["apellidos"]) ?>"
                                            >
                                                Eliminar
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="10" class="text-center text-secondary py-4">
                                    <?= $buscar !== ""
                                        ? "No se encontraron empleados con ese término."
                                        : "No hay empleados registrados." ?>
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card-footer bg-white">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
                <span class="text-secondary small">
                    Página <?= (int) $pagina ?> de <?= (int) $totalPaginas ?>
                </span>

                <nav aria-label="Paginación de empleados">
                    <ul class="pagination pagination-sm mb-0">
                        <li class="page-item <?= $pagina <= 1 ? "disabled" : "" ?>">
                            <a
                                class="page-link"
                                href="<?= $pagina <= 1
                                    ? "#"
                                    : escapar(urlPagina($pagina - 1, $buscar)) ?>"
                                aria-label="Página anterior"
                            >
                                Anterior
                            </a>
                        </li>

                        <li class="page-item active" aria-current="page">
                            <span class="page-link"><?= (int) $pagina ?></span>
                        </li>

                        <li class="page-item <?= $pagina >= $totalPaginas ? "disabled" : "" ?>">
                            <a
                                class="page-link"
                                href="<?= $pagina >= $totalPaginas
                                    ? "#"
                                    : escapar(urlPagina($pagina + 1, $buscar)) ?>"
                                aria-label="Página siguiente"
                            >
                                Siguiente
                            </a>
                        </li>
                    </ul>
                </nav>
            </div>
        </div>
    </div>
</main>

<div
    class="modal fade"
    id="modal_empleados"
    tabindex="-1"
    aria-labelledby="titulo_modal_empleados"
    aria-hidden="true"
>
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content">
            <form
                id="form_empleados"
                class="needs-validation"
                action="crud_empleado.php"
                method="post"
                novalidate
            >
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= escapar($csrfToken) ?>"
                >

                <input
                    type="hidden"
                    name="txt_id"
                    id="txt_id"
                    value="<?= $valorId ?>"
                >

                <div class="modal-header">
                    <div>
                        <h2 class="modal-title fs-5" id="titulo_modal_empleados">
                            Nuevo empleado
                        </h2>
                        <small class="text-secondary">
                            Los campos marcados con * son obligatorios.
                        </small>
                    </div>

                    <button
                        type="button"
                        class="btn-close"
                        data-bs-dismiss="modal"
                        aria-label="Cerrar"
                    ></button>
                </div>

                <div class="modal-body">
                    <?php if (isset($erroresFormulario["txt_id"])): ?>
                        <div class="alert alert-danger" role="alert">
                            <?= escapar($erroresFormulario["txt_id"]) ?>
                        </div>
                    <?php endif; ?>

                    <div class="row g-3">
                        <div class="col-md-4">
                            <label for="txt_codigo" class="form-label required">
                                Código
                            </label>
                            <input
                                type="text"
                                name="txt_codigo"
                                id="txt_codigo"
                                class="form-control<?= claseCampo("txt_codigo", $erroresFormulario) ?>"
                                value="<?= escapar($valorCodigo) ?>"
                                placeholder="Ejemplo: E001"
                                minlength="2"
                                maxlength="20"
                                pattern="[A-Za-z0-9-]{2,20}"
                                autocomplete="off"
                                required
                            >
                            <div class="valid-feedback">Código válido.</div>
                            <div class="invalid-feedback">
                                <?= escapar(mensajeCampo(
                                    "txt_codigo",
                                    $erroresFormulario,
                                    "Ingrese de 2 a 20 caracteres usando letras, números o guiones."
                                )) ?>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <label for="txt_nombres" class="form-label required">
                                Nombres
                            </label>
                            <input
                                type="text"
                                name="txt_nombres"
                                id="txt_nombres"
                                class="form-control<?= claseCampo("txt_nombres", $erroresFormulario) ?>"
                                value="<?= escapar($valorNombres) ?>"
                                placeholder="Ejemplo: Ana Lucía"
                                minlength="2"
                                maxlength="60"
                                pattern="[A-Za-zÁÉÍÓÚáéíóúÑñÜü' -]{2,60}"
                                autocomplete="given-name"
                                required
                            >
                            <div class="valid-feedback">Nombres válidos.</div>
                            <div class="invalid-feedback">
                                <?= escapar(mensajeCampo(
                                    "txt_nombres",
                                    $erroresFormulario,
                                    "Ingrese nombres válidos utilizando solamente letras."
                                )) ?>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <label for="txt_apellidos" class="form-label required">
                                Apellidos
                            </label>
                            <input
                                type="text"
                                name="txt_apellidos"
                                id="txt_apellidos"
                                class="form-control<?= claseCampo("txt_apellidos", $erroresFormulario) ?>"
                                value="<?= escapar($valorApellidos) ?>"
                                placeholder="Ejemplo: López Pérez"
                                minlength="2"
                                maxlength="60"
                                pattern="[A-Za-zÁÉÍÓÚáéíóúÑñÜü' -]{2,60}"
                                autocomplete="family-name"
                                required
                            >
                            <div class="valid-feedback">Apellidos válidos.</div>
                            <div class="invalid-feedback">
                                <?= escapar(mensajeCampo(
                                    "txt_apellidos",
                                    $erroresFormulario,
                                    "Ingrese apellidos válidos utilizando solamente letras."
                                )) ?>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <label for="txt_direccion" class="form-label">
                                Dirección
                            </label>
                            <input
                                type="text"
                                name="txt_direccion"
                                id="txt_direccion"
                                class="form-control<?= claseCampo("txt_direccion", $erroresFormulario) ?>"
                                value="<?= escapar($valorDireccion) ?>"
                                placeholder="Ejemplo: Zona 1, Ciudad"
                                maxlength="100"
                                autocomplete="street-address"
                            >
                            <div class="valid-feedback">Dirección válida.</div>
                            <div class="invalid-feedback">
                                <?= escapar(mensajeCampo(
                                    "txt_direccion",
                                    $erroresFormulario,
                                    "La dirección no puede superar los 100 caracteres."
                                )) ?>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <label for="txt_telefono" class="form-label">
                                Teléfono
                            </label>
                            <input
                                type="tel"
                                name="txt_telefono"
                                id="txt_telefono"
                                class="form-control<?= claseCampo("txt_telefono", $erroresFormulario) ?>"
                                value="<?= escapar($valorTelefono) ?>"
                                placeholder="Ejemplo: 55551234"
                                minlength="8"
                                maxlength="8"
                                pattern="[0-9]{8}"
                                inputmode="numeric"
                                autocomplete="tel"
                            >
                            <div class="valid-feedback">Teléfono válido.</div>
                            <div class="invalid-feedback">
                                <?= escapar(mensajeCampo(
                                    "txt_telefono",
                                    $erroresFormulario,
                                    "Ingrese un número de teléfono de 8 dígitos."
                                )) ?>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <label for="txt_fn" class="form-label required">
                                Fecha de nacimiento
                            </label>
                            <input
                                type="date"
                                name="txt_fn"
                                id="txt_fn"
                                class="form-control<?= claseCampo("txt_fn", $erroresFormulario) ?>"
                                value="<?= escapar($valorFechaNacimiento) ?>"
                                max="<?= date("Y-m-d") ?>"
                                required
                            >
                            <div class="valid-feedback">Fecha válida.</div>
                            <div class="invalid-feedback">
                                <?= escapar(mensajeCampo(
                                    "txt_fn",
                                    $erroresFormulario,
                                    "Seleccione una fecha válida que no sea futura."
                                )) ?>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label for="drop_puesto" class="form-label required">
                                Puesto
                            </label>
                            <select
                                class="form-select<?= claseCampo("drop_puesto", $erroresFormulario) ?>"
                                name="drop_puesto"
                                id="drop_puesto"
                                required
                            >
                                <option value="" disabled <?= $valorPuesto === 0 ? "selected" : "" ?>>
                                    Seleccione un puesto
                                </option>

                                <?php foreach ($puestos as $puesto): ?>
                                    <option
                                        value="<?= (int) $puesto["id_puesto"] ?>"
                                        <?= $valorPuesto === (int) $puesto["id_puesto"]
                                            ? "selected"
                                            : "" ?>
                                    >
                                        <?= escapar($puesto["puesto"]) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="valid-feedback">Puesto seleccionado.</div>
                            <div class="invalid-feedback">
                                <?= escapar(mensajeCampo(
                                    "drop_puesto",
                                    $erroresFormulario,
                                    "Seleccione un puesto válido."
                                )) ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button
                        type="button"
                        class="btn btn-outline-secondary"
                        data-bs-dismiss="modal"
                    >
                        Cancelar
                    </button>

                    <button
                        type="submit"
                        name="btn_modificar"
                        id="btn_modificar"
                        class="btn btn-success d-none"
                    >
                        Guardar cambios
                    </button>

                    <button
                        type="submit"
                        name="btn_agregar"
                        id="btn_agregar"
                        class="btn btn-primary"
                    >
                        Agregar empleado
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<div
    class="modal fade"
    id="modal_confirmar_eliminar"
    tabindex="-1"
    aria-labelledby="titulo_modal_eliminar"
    aria-hidden="true"
>
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form action="crud_empleado.php" method="post">
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= escapar($csrfToken) ?>"
                >
                <input
                    type="hidden"
                    name="txt_id"
                    id="txt_id_eliminar"
                    value="0"
                >

                <div class="modal-header">
                    <h2 class="modal-title fs-5" id="titulo_modal_eliminar">
                        Confirmar eliminación
                    </h2>
                    <button
                        type="button"
                        class="btn-close"
                        data-bs-dismiss="modal"
                        aria-label="Cerrar"
                    ></button>
                </div>

                <div class="modal-body">
                    <p class="mb-1">
                        ¿Está seguro de que desea eliminar a
                        <strong id="nombre_empleado_eliminar"></strong>?
                    </p>
                    <small class="text-secondary">
                        Esta acción no se puede deshacer.
                    </small>
                </div>

                <div class="modal-footer">
                    <button
                        type="button"
                        class="btn btn-outline-secondary"
                        data-bs-dismiss="modal"
                    >
                        Cancelar
                    </button>
                    <button
                        type="submit"
                        name="btn_eliminar"
                        class="btn btn-danger"
                    >
                        Sí, eliminar
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script
    src="https://cdn.jsdelivr.net/npm/bootstrap@5.0.2/dist/js/bootstrap.bundle.min.js"
    integrity="sha384-MrcW6ZMFYlzcLA8Nl+NtUVF0sA7MsXsP1UyJoMp4YLEuNSfAP+JcXn/tWtIaxVXM"
    crossorigin="anonymous"
></script>

<script>
    "use strict";

    const modalElemento = document.getElementById("modal_empleados");
    const modalEmpleados = new bootstrap.Modal(modalElemento);
    const formulario = document.getElementById("form_empleados");
    const tituloModal = document.getElementById("titulo_modal_empleados");

    const btnNuevo = document.getElementById("btn_nuevo");
    const btnAgregar = document.getElementById("btn_agregar");
    const btnModificar = document.getElementById("btn_modificar");
    const campoFecha = document.getElementById("txt_fn");

    const modalEliminarElemento = document.getElementById("modal_confirmar_eliminar");
    const modalConfirmarEliminar = new bootstrap.Modal(modalEliminarElemento);
    const txtIdEliminar = document.getElementById("txt_id_eliminar");
    const nombreEmpleadoEliminar = document.getElementById("nombre_empleado_eliminar");

    function mostrarBotonesNuevo() {
        btnAgregar.classList.remove("d-none");
        btnModificar.classList.add("d-none");
    }

    function mostrarBotonesEdicion() {
        btnAgregar.classList.add("d-none");
        btnModificar.classList.remove("d-none");
    }

    function limpiarErroresServidor() {
        formulario.querySelectorAll(".is-invalid").forEach(function (campo) {
            campo.classList.remove("is-invalid");
        });
    }

    function prepararNuevoEmpleado() {
        formulario.reset();
        formulario.classList.remove("was-validated");
        limpiarErroresServidor();

        document.getElementById("txt_id").value = 0;
        tituloModal.textContent = "Nuevo empleado";
        mostrarBotonesNuevo();
        modalEmpleados.show();
    }

    function prepararEdicionEmpleado(boton) {
        formulario.reset();
        formulario.classList.remove("was-validated");
        limpiarErroresServidor();

        document.getElementById("txt_id").value = boton.dataset.id;
        document.getElementById("txt_codigo").value = boton.dataset.codigo;
        document.getElementById("txt_nombres").value = boton.dataset.nombres;
        document.getElementById("txt_apellidos").value = boton.dataset.apellidos;
        document.getElementById("txt_direccion").value = boton.dataset.direccion;
        document.getElementById("txt_telefono").value = boton.dataset.telefono;
        document.getElementById("txt_fn").value = boton.dataset.nacimiento;
        document.getElementById("drop_puesto").value = boton.dataset.idPuesto;

        tituloModal.textContent = "Editar empleado";
        mostrarBotonesEdicion();
        modalEmpleados.show();
    }

    function validarFechaNacimiento() {
        if (campoFecha.value && campoFecha.value > campoFecha.max) {
            campoFecha.setCustomValidity(
                "La fecha de nacimiento no puede ser futura."
            );
        } else {
            campoFecha.setCustomValidity("");
        }
    }

    if (btnNuevo) {
        btnNuevo.addEventListener("click", prepararNuevoEmpleado);
    }

    document.querySelectorAll(".btn-editar").forEach(function (boton) {
        boton.addEventListener("click", function () {
            prepararEdicionEmpleado(boton);
        });
    });

    document.querySelectorAll(".btn-eliminar-tabla").forEach(function (boton) {
        boton.addEventListener("click", function () {
            txtIdEliminar.value = boton.dataset.id;
            nombreEmpleadoEliminar.textContent = boton.dataset.nombre;
            modalConfirmarEliminar.show();
        });
    });

    campoFecha.addEventListener("input", validarFechaNacimiento);

    formulario.querySelectorAll("input, select").forEach(function (campo) {
        campo.addEventListener("input", function () {
            campo.classList.remove("is-invalid");
        });

        campo.addEventListener("change", function () {
            campo.classList.remove("is-invalid");
        });
    });

    formulario.addEventListener("submit", function (evento) {
        validarFechaNacimiento();

        if (!formulario.checkValidity()) {
            evento.preventDefault();
            evento.stopPropagation();
        }

        formulario.classList.add("was-validated");
    });

    modalElemento.addEventListener("shown.bs.modal", function () {
        document.getElementById("txt_codigo").focus();
    });

    <?php if ($abrirModal): ?>
        document.addEventListener("DOMContentLoaded", function () {
            <?php if ($modoModal === "editar"): ?>
                tituloModal.textContent = "Editar empleado";
                mostrarBotonesEdicion();
            <?php else: ?>
                tituloModal.textContent = "Nuevo empleado";
                mostrarBotonesNuevo();
            <?php endif; ?>

            modalEmpleados.show();
        });
    <?php endif; ?>
</script>

</body>
</html>