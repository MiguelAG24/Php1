<?php
session_start();

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once "datos_conexion.php";

/*
 * Redirige al listado después de procesar una operación.
 */
function redirigirAlListado(): void
{
    header("Location: index.php");
    exit;
}

/*
 * Guarda un mensaje para mostrarlo después de la redirección.
 */
function guardarMensaje(string $tipo, string $texto): void
{
    $_SESSION["mensaje"] = [
        "tipo" => $tipo,
        "texto" => $texto,
    ];
}

/*
 * Devuelve la longitud de un texto, incluyendo letras con tilde.
 */
function longitudTexto(string $texto): int
{
    if (function_exists("mb_strlen")) {
        return mb_strlen($texto, "UTF-8");
    }

    return strlen($texto);
}

/*
 * Comprueba que una fecha tenga el formato YYYY-MM-DD y sea real.
 */
function fechaValida(string $fecha): bool
{
    $objetoFecha = DateTime::createFromFormat("Y-m-d", $fecha);
    $erroresFecha = DateTime::getLastErrors();

    if ($objetoFecha === false) {
        return false;
    }

    if (
        is_array($erroresFecha)
        && ($erroresFecha["warning_count"] > 0 || $erroresFecha["error_count"] > 0)
    ) {
        return false;
    }

    return $objetoFecha->format("Y-m-d") === $fecha;
}

/*
 * Guarda los datos y errores para volver a abrir la modal.
 */
function conservarFormulario(array $datos, array $errores, string $modo): void
{
    $_SESSION["datos_formulario"] = $datos;
    $_SESSION["errores_formulario"] = $errores;
    $_SESSION["abrir_modal"] = true;
    $_SESSION["modo_modal"] = $modo;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    redirigirAlListado();
}

/*
 * Validación del token CSRF.
 */
$tokenSesion = $_SESSION["csrf_token"] ?? "";
$tokenFormulario = $_POST["csrf_token"] ?? "";

if (
    $tokenSesion === ""
    || $tokenFormulario === ""
    || !hash_equals($tokenSesion, $tokenFormulario)
) {
    guardarMensaje(
        "danger",
        "La solicitud no es válida o la sesión expiró. Vuelva a intentarlo."
    );
    redirigirAlListado();
}

/*
 * Determinar qué operación solicitó el usuario.
 */
$operacion = "";

if (isset($_POST["btn_agregar"])) {
    $operacion = "agregar";
} elseif (isset($_POST["btn_modificar"])) {
    $operacion = "modificar";
} elseif (isset($_POST["btn_eliminar"])) {
    $operacion = "eliminar";
}

if ($operacion === "") {
    guardarMensaje("danger", "No se pudo identificar la operación solicitada.");
    redirigirAlListado();
}

/*
 * Obtener y limpiar los datos recibidos.
 */
$txt_id = filter_input(INPUT_POST, "txt_id", FILTER_VALIDATE_INT);
$txt_id = $txt_id !== false && $txt_id !== null ? $txt_id : 0;

$txt_codigo = trim((string) ($_POST["txt_codigo"] ?? ""));
$txt_nombres = trim((string) ($_POST["txt_nombres"] ?? ""));
$txt_apellidos = trim((string) ($_POST["txt_apellidos"] ?? ""));
$txt_direccion = trim((string) ($_POST["txt_direccion"] ?? ""));
$txt_telefono = trim((string) ($_POST["txt_telefono"] ?? ""));
$txt_fn = trim((string) ($_POST["txt_fn"] ?? ""));

$drop_puesto = filter_input(INPUT_POST, "drop_puesto", FILTER_VALIDATE_INT);
$drop_puesto = $drop_puesto !== false && $drop_puesto !== null
    ? $drop_puesto
    : 0;

$datosFormulario = [
    "txt_id" => $txt_id,
    "txt_codigo" => $txt_codigo,
    "txt_nombres" => $txt_nombres,
    "txt_apellidos" => $txt_apellidos,
    "txt_direccion" => $txt_direccion,
    "txt_telefono" => $txt_telefono,
    "txt_fn" => $txt_fn,
    "drop_puesto" => $drop_puesto,
];

$errores = [];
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

    /*
     * Para modificar o eliminar, el identificador debe ser válido
     * y el empleado debe existir.
     */
    if ($operacion === "modificar" || $operacion === "eliminar") {
        if ($txt_id <= 0) {
            $errores["txt_id"] = "El identificador del empleado no es válido.";
        } else {
            $consultaExiste = $db_conexion->prepare(
                "SELECT id_empleado
                 FROM empleados
                 WHERE id_empleado = ?
                 LIMIT 1"
            );
            $consultaExiste->bind_param("i", $txt_id);
            $consultaExiste->execute();
            $consultaExiste->store_result();

            if ($consultaExiste->num_rows === 0) {
                $errores["txt_id"] = "El empleado seleccionado no existe.";
            }

            $consultaExiste->close();
        }
    }

    /*
     * La eliminación únicamente necesita un ID y un token válidos.
     */
    if ($operacion === "eliminar") {
        if (!empty($errores)) {
            guardarMensaje("danger", reset($errores));
            redirigirAlListado();
        }

        $eliminar = $db_conexion->prepare(
            "DELETE FROM empleados WHERE id_empleado = ?"
        );
        $eliminar->bind_param("i", $txt_id);
        $eliminar->execute();

        if ($eliminar->affected_rows !== 1) {
            throw new RuntimeException("No se eliminó el registro esperado.");
        }

        $eliminar->close();

        $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
        guardarMensaje("success", "Empleado eliminado correctamente.");
        redirigirAlListado();
    }

    /*
     * Validaciones de los campos obligatorios y sus formatos.
     */
    if ($txt_codigo === "") {
        $errores["txt_codigo"] = "El código del empleado es obligatorio.";
    } elseif (
        longitudTexto($txt_codigo) < 2
        || longitudTexto($txt_codigo) > 20
        || !preg_match('/^[A-Za-z0-9-]+$/', $txt_codigo)
    ) {
        $errores["txt_codigo"] =
            "El código debe tener de 2 a 20 caracteres: letras, números o guiones.";
    }

    if ($txt_nombres === "") {
        $errores["txt_nombres"] = "Los nombres son obligatorios.";
    } elseif (
        longitudTexto($txt_nombres) < 2
        || longitudTexto($txt_nombres) > 60
        || !preg_match("/^[\\p{L}\\s'-]+$/u", $txt_nombres)
    ) {
        $errores["txt_nombres"] =
            "Los nombres solamente pueden contener letras, espacios, apóstrofes o guiones.";
    }

    if ($txt_apellidos === "") {
        $errores["txt_apellidos"] = "Los apellidos son obligatorios.";
    } elseif (
        longitudTexto($txt_apellidos) < 2
        || longitudTexto($txt_apellidos) > 60
        || !preg_match("/^[\\p{L}\\s'-]+$/u", $txt_apellidos)
    ) {
        $errores["txt_apellidos"] =
            "Los apellidos solamente pueden contener letras, espacios, apóstrofes o guiones.";
    }

    if (longitudTexto($txt_direccion) > 100) {
        $errores["txt_direccion"] =
            "La dirección no puede superar los 100 caracteres.";
    }

    if ($txt_telefono !== "" && !preg_match('/^[0-9]{8}$/', $txt_telefono)) {
        $errores["txt_telefono"] =
            "El teléfono debe contener exactamente 8 dígitos.";
    }

    if ($txt_fn === "") {
        $errores["txt_fn"] = "La fecha de nacimiento es obligatoria.";
    } elseif (!fechaValida($txt_fn)) {
        $errores["txt_fn"] = "La fecha de nacimiento no es válida.";
    } else {
        $fechaNacimiento = new DateTime($txt_fn);
        $fechaActual = new DateTime("today");

        if ($fechaNacimiento > $fechaActual) {
            $errores["txt_fn"] =
                "La fecha de nacimiento no puede ser posterior a la fecha actual.";
        }
    }

    if ($drop_puesto <= 0) {
        $errores["drop_puesto"] = "Debe seleccionar un puesto.";
    } else {
        $consultaPuesto = $db_conexion->prepare(
            "SELECT id_puesto
             FROM puestos
             WHERE id_puesto = ?
             LIMIT 1"
        );
        $consultaPuesto->bind_param("i", $drop_puesto);
        $consultaPuesto->execute();
        $consultaPuesto->store_result();

        if ($consultaPuesto->num_rows === 0) {
            $errores["drop_puesto"] =
                "El puesto seleccionado no existe en la base de datos.";
        }

        $consultaPuesto->close();
    }

    /*
     * Validar que el código no esté repetido.
     * Al modificar, se excluye el mismo empleado.
     */
    if (!isset($errores["txt_codigo"])) {
        if ($operacion === "modificar") {
            $consultaCodigo = $db_conexion->prepare(
                "SELECT id_empleado
                 FROM empleados
                 WHERE codigo = ? AND id_empleado <> ?
                 LIMIT 1"
            );
            $consultaCodigo->bind_param("si", $txt_codigo, $txt_id);
        } else {
            $consultaCodigo = $db_conexion->prepare(
                "SELECT id_empleado
                 FROM empleados
                 WHERE codigo = ?
                 LIMIT 1"
            );
            $consultaCodigo->bind_param("s", $txt_codigo);
        }

        $consultaCodigo->execute();
        $consultaCodigo->store_result();

        if ($consultaCodigo->num_rows > 0) {
            $errores["txt_codigo"] = "El código ingresado ya existe.";
        }

        $consultaCodigo->close();
    }

    if (!empty($errores)) {
        $modo = $operacion === "modificar" ? "editar" : "nuevo";
        conservarFormulario($datosFormulario, $errores, $modo);
        guardarMensaje("danger", "Los datos ingresados no son válidos.");
        redirigirAlListado();
    }

    /*
     * Registrar empleado.
     */
    if ($operacion === "agregar") {
        $insertar = $db_conexion->prepare(
            "INSERT INTO empleados
             (
                 codigo,
                 nombres,
                 apellidos,
                 direccion,
                 telefono,
                 fecha_nacimiento,
                 id_puesto,
                 created_at,
                 updated_at
             )
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())"
        );

        $insertar->bind_param(
            "ssssssi",
            $txt_codigo,
            $txt_nombres,
            $txt_apellidos,
            $txt_direccion,
            $txt_telefono,
            $txt_fn,
            $drop_puesto
        );
        $insertar->execute();
        $insertar->close();

        $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
        guardarMensaje("success", "Empleado registrado correctamente.");
        redirigirAlListado();
    }

    /*
     * Modificar empleado. created_at no se cambia y updated_at sí.
     */
    if ($operacion === "modificar") {
        $modificar = $db_conexion->prepare(
            "UPDATE empleados
             SET codigo = ?,
                 nombres = ?,
                 apellidos = ?,
                 direccion = ?,
                 telefono = ?,
                 fecha_nacimiento = ?,
                 id_puesto = ?,
                 updated_at = NOW()
             WHERE id_empleado = ?"
        );

        $modificar->bind_param(
            "ssssssii",
            $txt_codigo,
            $txt_nombres,
            $txt_apellidos,
            $txt_direccion,
            $txt_telefono,
            $txt_fn,
            $drop_puesto,
            $txt_id
        );
        $modificar->execute();

        if ($modificar->affected_rows < 0) {
            throw new RuntimeException("No se pudo modificar el registro.");
        }

        $modificar->close();

        $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
        guardarMensaje("success", "Empleado modificado correctamente.");
        redirigirAlListado();
    }
} catch (mysqli_sql_exception $error) {
    /*
     * No se muestra al usuario el detalle técnico de MySQL.
     * El código 1062 corresponde a una llave única duplicada.
     */
    if ((int) $error->getCode() === 1062) {
        $errores["txt_codigo"] = "El código ingresado ya existe.";
        $modo = $operacion === "modificar" ? "editar" : "nuevo";
        conservarFormulario($datosFormulario, $errores, $modo);
        guardarMensaje("danger", "El código ingresado ya existe.");
    } else {
        guardarMensaje(
            "danger",
            "No se pudo completar la operación. Inténtelo nuevamente."
        );
    }

    redirigirAlListado();
} catch (Throwable $error) {
    guardarMensaje(
        "danger",
        "No se pudo completar la operación. Inténtelo nuevamente."
    );
    redirigirAlListado();
} finally {
    if ($db_conexion instanceof mysqli) {
        $db_conexion->close();
    }
}