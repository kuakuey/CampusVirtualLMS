<?php
require_once __DIR__ . '/includes/funciones.php';
requiere_sesion();

$usuario = usuario_actual();
[$id, $seccionCurso] = parsear_seccion_curso();
$curso = obtener_curso($id);

if (!$curso) {
    mensaje_flash('danger', 'Curso no encontrado.');
    redirigir('cursos.php');
}

$esPropietario = es_propietario_curso($curso, $usuario);
$puedeEliminar = puede_eliminar_curso($curso, $usuario);
$esDocenteAsignado = $esPropietario || ($usuario['role'] === 'teacher' && es_docente_modulo_curso($id, (int) $usuario['id']));
$matriculado = esta_matriculado($id);
$vistaPrevia = !$esDocenteAsignado && !$matriculado && $usuario['role'] === 'student' && $curso['status'] === 'published';

if (!$esDocenteAsignado && !$matriculado && !$vistaPrevia) {
    mensaje_flash('danger', 'No tienes acceso a este curso.');
    redirigir($usuario['role'] === 'student' ? 'catalogo.php' : 'cursos.php');
}

$pestaña = $_GET['pestaña'] ?? 'lecciones';
$pestañasPermitidas = ['lecciones', 'tareas', 'foro', 'estudiantes', 'asistencia', 'asistencia-sesion'];
if (!in_array($pestaña, $pestañasPermitidas, true)) {
    $pestaña = 'lecciones';
}
if ($pestaña === 'estudiantes' && !$esPropietario) {
    $pestaña = 'lecciones';
}
if ($pestaña === 'asistencia' && !$esPropietario) {
    $pestaña = 'lecciones';
}
if ($pestaña === 'asistencia-sesion' && !$esDocenteAsignado) {
    $pestaña = 'lecciones';
}

if ($seccionCurso === 'asistencia') {
    if (!$esPropietario) {
        mensaje_flash('danger', 'No tienes acceso a la asistencia de este curso.');
        redirigir('curso.php?id=' . $id);
    }
    $extra = $_GET;
    unset($extra['id']);
    redirigir(url_asistencia_curso($id, $extra));
}

// --- Acciones POST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificar_csrf();
    $accion = $_POST['accion'] ?? '';

    if ($accion === 'inscribirme' && $vistaPrevia) {
        $resultado = intentar_inscripcion_curso($curso, trim($_POST['clave_inscripcion'] ?? ''));
        mensaje_flash($resultado['tipo'], $resultado['mensaje']);
        redirigir('curso.php?id=' . $id);
    }

    if ($vistaPrevia) {
        redirigir('curso.php?id=' . $id);
    }

    if ($accion === 'reordenar_lecciones' && $esPropietario) {
        header('Content-Type: application/json; charset=utf-8');
        $token = $_POST['token_csrf'] ?? '';
        if (!hash_equals(token_csrf(), $token)) {
            echo json_encode(['ok' => false, 'mensaje' => 'Token de seguridad inválido.']);
            exit;
        }
        $idSubcurso = (int) ($_POST['subcourse_id'] ?? 0);
        $orden = json_decode($_POST['orden'] ?? '[]', true);
        if (!is_array($orden)) {
            $orden = [];
        }
        $exito = $idSubcurso > 0 && reordenar_lecciones_curso($orden, $id, $idSubcurso);
        echo json_encode($exito
            ? ['ok' => true]
            : ['ok' => false, 'mensaje' => 'No se pudo guardar el orden.']);
        exit;
    }

    if ($accion === 'agregar_leccion' && $esPropietario) {
        $title = trim($_POST['title'] ?? '');
        $content = trim($_POST['content'] ?? '');
        $video = trim($_POST['video_url'] ?? '');
        $lessonDate = trim($_POST['lesson_date'] ?? '');
        $idSubcurso = (int) ($_POST['subcourse_id'] ?? 0);
        if ($lessonDate !== '' && strtotime($lessonDate)) {
            $lessonDate = date('Y-m-d', strtotime($lessonDate));
            $title = $title . ' ' . date('d/m/Y', strtotime($lessonDate));
        } else {
            $lessonDate = null;
        }
        if ($title !== '') {
            if ($idSubcurso <= 0 || !obtener_subcurso($idSubcurso, $id)) {
                $idSubcurso = asegurar_subcurso_default($id);
            }
            $order = obtener_siguiente_orden_leccion($idSubcurso);
            $adjunto = !empty($_FILES['documento']['name']) ? subir_archivo($_FILES['documento'], 'lecciones') : null;
            $stmt = bd()->prepare('INSERT INTO lessons (course_id, subcourse_id, title, lesson_date, content, video_url, sort_order, attachment) VALUES (?,?,?,?,?,?,?,?)');
            $stmt->execute([$id, $idSubcurso, $title, $lessonDate, $content, $video ?: null, $order, $adjunto]);
            mensaje_flash('success', 'Lección creada.');
        }
        $redirectModulo = $idSubcurso > 0 ? "&modulo=$idSubcurso" : '';
        redirigir("curso.php?id=$id&pestaña=lecciones$redirectModulo");
    }

    if ($accion === 'agregar_subcurso' && $esPropietario) {
        $title = trim($_POST['title'] ?? '');
        $order = (int) ($_POST['sort_order'] ?? 0);
        $idDocente = id_docente_asignable((int) ($_POST['teacher_id'] ?? 0));
        if ($title !== '') {
            if ($order <= 0) {
                $order = contar_subcursos_curso($id) + 1;
            }
            $stmt = bd()->prepare('INSERT INTO subcourses (course_id, title, teacher_id, sort_order) VALUES (?,?,?,?)');
            $stmt->execute([$id, $title, $idDocente, $order]);
            $idNuevoModulo = (int) bd()->lastInsertId();
            mensaje_flash('success', 'Módulo creado.');
            redirigir("curso.php?id=$id&pestaña=lecciones&modulo=$idNuevoModulo");
        }
        redirigir("curso.php?id=$id&pestaña=lecciones");
    }

    if ($accion === 'editar_subcurso' && $esPropietario) {
        $idSubcurso = (int) ($_POST['subcourse_id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $order = (int) ($_POST['sort_order'] ?? 0);
        $idDocente = id_docente_asignable((int) ($_POST['teacher_id'] ?? 0));
        if ($title !== '' && obtener_subcurso($idSubcurso, $id)) {
            $stmt = bd()->prepare('UPDATE subcourses SET title=?, teacher_id=?, sort_order=? WHERE id=? AND course_id=?');
            $stmt->execute([$title, $idDocente, $order, $idSubcurso, $id]);
            mensaje_flash('success', 'Módulo actualizado.');
        }
        redirigir("curso.php?id=$id&pestaña=lecciones&modulo=$idSubcurso");
    }

    if ($accion === 'eliminar_subcurso' && $puedeEliminar) {
        $idSubcurso = (int) ($_POST['subcourse_id'] ?? 0);
        if (obtener_subcurso($idSubcurso, $id)) {
            $consulta = bd()->prepare('SELECT attachment FROM lessons WHERE subcourse_id = ? AND attachment IS NOT NULL AND attachment != ""');
            $consulta->execute([$idSubcurso]);
            foreach ($consulta->fetchAll() as $fila) {
                eliminar_archivo_subida($fila['attachment'] ?? null);
            }
            $stmt = bd()->prepare('DELETE FROM subcourses WHERE id = ? AND course_id = ?');
            $stmt->execute([$idSubcurso, $id]);
            mensaje_flash('success', 'Subcurso eliminado.');
        }
        redirigir("curso.php?id=$id&pestaña=lecciones");
    }

    if ($accion === 'eliminar_leccion' && $puedeEliminar) {
        $lessonId = (int) ($_POST['lesson_id'] ?? 0);
        $consulta = bd()->prepare('SELECT attachment FROM lessons WHERE id = ? AND course_id = ?');
        $consulta->execute([$lessonId, $id]);
        if ($fila = $consulta->fetch()) {
            eliminar_archivo_subida($fila['attachment'] ?? null);
        }
        $stmt = bd()->prepare('DELETE FROM lessons WHERE id = ? AND course_id = ?');
        $stmt->execute([$lessonId, $id]);
        mensaje_flash('success', 'Lección eliminada.');
        redirigir("curso.php?id=$id&pestaña=lecciones");
    }

    if ($accion === 'agregar_tarea' && $esPropietario) {
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $due = $_POST['due_date'] ?? null;
        $max = (float) ($_POST['max_score'] ?? 100);
        $allowUpload = !empty($_POST['allow_upload']) ? 1 : 0;
        if ($title !== '') {
            $due = $due ? date('Y-m-d H:i:s', strtotime($due)) : null;
            $stmt = bd()->prepare('INSERT INTO assignments (course_id, title, description, due_date, max_score, allow_upload) VALUES (?,?,?,?,?,?)');
            $stmt->execute([$id, $title, $description, $due, $max, $allowUpload]);
            mensaje_flash('success', 'Tarea creada.');
        }
        redirigir("curso.php?id=$id&pestaña=tareas");
    }

    if ($accion === 'eliminar_tarea' && $puedeEliminar) {
        $aid = (int) ($_POST['assignment_id'] ?? 0);
        $stmt = bd()->prepare('DELETE FROM assignments WHERE id = ? AND course_id = ?');
        $stmt->execute([$aid, $id]);
        mensaje_flash('success', 'Tarea eliminada.');
        redirigir("curso.php?id=$id&pestaña=tareas");
    }

    if ($accion === 'toggle_subida_tarea' && $esPropietario) {
        $aid = (int) ($_POST['assignment_id'] ?? 0);
        $stmt = bd()->prepare('UPDATE assignments SET allow_upload = IF(allow_upload = 1, 0, 1) WHERE id = ? AND course_id = ?');
        $stmt->execute([$aid, $id]);
        mensaje_flash('success', 'Configuración de subida actualizada.');
        redirigir("curso.php?id=$id&pestaña=tareas");
    }

    if ($accion === 'entregar_tarea' && $matriculado) {
        $aid = (int) ($_POST['assignment_id'] ?? 0);
        $content = trim($_POST['content'] ?? '');
        $check = bd()->prepare('SELECT id, allow_upload FROM assignments WHERE id = ? AND course_id = ?');
        $check->execute([$aid, $id]);
        if ($tarea = $check->fetch()) {
            $permiteSubida = !empty($tarea['allow_upload']);
            $filePath = null;
            if ($permiteSubida && !empty($_FILES['file']['name'])) {
                $filePath = subir_archivo($_FILES['file'], 'entregas');
            }
            $exists = bd()->prepare('SELECT id FROM submissions WHERE assignment_id = ? AND student_id = ?');
            $exists->execute([$aid, $usuario['id']]);
            if ($row = $exists->fetch()) {
                if ($permiteSubida) {
                    $stmt = bd()->prepare('UPDATE submissions SET content=?, file_path=COALESCE(?, file_path), submitted_at=NOW() WHERE id=?');
                    $stmt->execute([$content, $filePath, $row['id']]);
                } else {
                    $stmt = bd()->prepare('UPDATE submissions SET content=?, submitted_at=NOW() WHERE id=?');
                    $stmt->execute([$content, $row['id']]);
                }
            } else {
                $stmt = bd()->prepare('INSERT INTO submissions (assignment_id, student_id, content, file_path) VALUES (?,?,?,?)');
                $stmt->execute([$aid, $usuario['id'], $content, $filePath]);
            }
            mensaje_flash('success', 'Entrega enviada.');
        }
        redirigir("curso.php?id=$id&pestaña=tareas");
    }

    if ($accion === 'calificar_entrega' && $esPropietario) {
        $sid = (int) ($_POST['submission_id'] ?? 0);
        $score = (float) ($_POST['score'] ?? 0);
        $feedback = trim($_POST['feedback'] ?? '');
        $check = bd()->prepare(
            'SELECT s.id FROM submissions s JOIN assignments a ON a.id = s.assignment_id WHERE s.id = ? AND a.course_id = ?'
        );
        $check->execute([$sid, $id]);
        if ($check->fetch()) {
            $exists = bd()->prepare('SELECT id FROM grades WHERE submission_id = ?');
            $exists->execute([$sid]);
            if ($g = $exists->fetch()) {
                $stmt = bd()->prepare('UPDATE grades SET score=?, feedback=?, graded_by=?, graded_at=NOW() WHERE id=?');
                $stmt->execute([$score, $feedback, $usuario['id'], $g['id']]);
            } else {
                $stmt = bd()->prepare('INSERT INTO grades (submission_id, score, feedback, graded_by) VALUES (?,?,?,?)');
                $stmt->execute([$sid, $score, $feedback, $usuario['id']]);
            }
            mensaje_flash('success', 'Calificación guardada.');
        }
        redirigir("curso.php?id=$id&pestaña=tareas");
    }

    if ($accion === 'agregar_tema' && ($esPropietario || $matriculado)) {
        $title = trim($_POST['title'] ?? '');
        $body = trim($_POST['body'] ?? '');
        if ($title !== '' && $body !== '') {
            $stmt = bd()->prepare('INSERT INTO forum_topics (course_id, author_id, title, body) VALUES (?,?,?,?)');
            $stmt->execute([$id, $usuario['id'], $title, $body]);
            mensaje_flash('success', 'Tema publicado.');
        }
        redirigir("curso.php?id=$id&pestaña=foro");
    }

    if ($accion === 'agregar_respuesta' && ($esPropietario || $matriculado)) {
        $idTema = (int) ($_POST['topic_id'] ?? 0);
        $body = trim($_POST['body'] ?? '');
        $check = bd()->prepare('SELECT id FROM forum_topics WHERE id = ? AND course_id = ?');
        $check->execute([$idTema, $id]);
        if ($check->fetch() && $body !== '') {
            $stmt = bd()->prepare('INSERT INTO forum_replies (topic_id, author_id, body) VALUES (?,?,?)');
            $stmt->execute([$idTema, $usuario['id'], $body]);
            mensaje_flash('success', 'Respuesta publicada.');
        }
        redirigir("curso.php?id=$id&pestaña=foro&tema=$idTema");
    }

    if ($accion === 'retirar_estudiante' && $esPropietario) {
        $idEstudiante = (int) ($_POST['id_estudiante'] ?? 0);
        $consulta = bd()->prepare('DELETE FROM enrollments WHERE course_id = ? AND student_id = ?');
        $consulta->execute([$id, $idEstudiante]);
        mensaje_flash('success', 'Estudiante retirado del curso.');
        redirigir("curso.php?id=$id&pestaña=estudiantes");
    }

    if ($accion === 'matricular_estudiante' && puede_matricular_manual()) {
        $ids = $_POST['id_estudiante'] ?? [];
        if (!is_array($ids)) {
            $ids = $ids !== '' && $ids !== null ? [$ids] : [];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            mensaje_flash('warning', 'Elige al menos un estudiante.');
            redirigir("curso.php?id=$id&pestaña=estudiantes");
        }
        $marcadores = implode(',', array_fill(0, count($ids), '?'));
        $consulta = bd()->prepare("SELECT id, name, role, status FROM users WHERE id IN ($marcadores)");
        $consulta->execute($ids);
        $porId = [];
        foreach ($consulta->fetchAll() as $fila) {
            $porId[(int) $fila['id']] = $fila;
        }
        $matriculados = [];
        foreach ($ids as $idEstudiante) {
            $estudiante = $porId[$idEstudiante] ?? null;
            if (!$estudiante || ($estudiante['role'] ?? '') !== 'student' || empty($estudiante['status'])) {
                continue;
            }
            if (esta_matriculado($id, $idEstudiante)) {
                continue;
            }
            if (inscribir_estudiante_en_curso($id, $idEstudiante)) {
                $matriculados[] = $estudiante['name'];
            }
        }
        $total = count($matriculados);
        if ($total === 1) {
            mensaje_flash('success', '«' . $matriculados[0] . '» quedó matriculado en el curso.');
        } elseif ($total > 1) {
            mensaje_flash('success', $total . ' estudiantes quedaron matriculados en el curso.');
        } else {
            mensaje_flash('danger', 'No se pudo matricular a los estudiantes seleccionados.');
        }
        redirigir("curso.php?id=$id&pestaña=estudiantes");
    }

    if ($accion === 'eliminar_curso' && $puedeEliminar) {
        limpiar_archivos_curso($id);
        $stmt = bd()->prepare('DELETE FROM courses WHERE id = ?');
        $stmt->execute([$id]);
        mensaje_flash('success', 'Curso eliminado.');
        redirigir('cursos.php');
    }
}

if ($pestaña === 'asistencia') {
    require __DIR__ . '/includes/asistencia-curso-controlador.php';
}

// --- Datos por pestaña ---
$subcursos = obtener_subcursos_curso($id);
$lecciones = obtener_lecciones_curso($id);
// Docente de módulo (no titular): solo ve los módulos que imparte
if (!$esPropietario && $usuario['role'] === 'teacher' && $esDocenteAsignado) {
    $idDocenteActual = (int) $usuario['id'];
    $subcursos = array_values(array_filter($subcursos, static function (array $subcurso) use ($idDocenteActual): bool {
        return (int) ($subcurso['teacher_id'] ?? 0) === $idDocenteActual;
    }));
    $idsModulosDocente = array_map(static function (array $subcurso): int {
        return (int) $subcurso['id'];
    }, $subcursos);
    $lecciones = array_values(array_filter($lecciones, static function (array $leccion) use ($idsModulosDocente): bool {
        return in_array((int) ($leccion['subcourse_id'] ?? 0), $idsModulosDocente, true);
    }));
}
$docentes = $esPropietario ? obtener_docentes_activos() : [];
$mostrarSubcursos = count($subcursos) > 1;
$leccionesPorSubcurso = [];
foreach ($lecciones as $leccion) {
    $idSubcurso = (int) ($leccion['subcourse_id'] ?? 0);
    if ($idSubcurso > 0) {
        $leccionesPorSubcurso[$idSubcurso][] = $leccion;
    }
}
$idModuloActivo = (int) ($_GET['modulo'] ?? 0);
$subcursoActivo = null;
if ($subcursos) {
    foreach ($subcursos as $subcurso) {
        if ((int) $subcurso['id'] === $idModuloActivo) {
            $subcursoActivo = $subcurso;
            break;
        }
    }
    if (!$subcursoActivo) {
        $subcursoActivo = $subcursos[0];
        $idModuloActivo = (int) $subcursoActivo['id'];
    }
}
$leccionesModuloActivo = $mostrarSubcursos ? ($leccionesPorSubcurso[$idModuloActivo] ?? []) : $lecciones;
$listaLeccionesVista = $mostrarSubcursos ? $leccionesModuloActivo : $lecciones;
$idSubcursoLista = $mostrarSubcursos
    ? $idModuloActivo
    : (int) ($listaLeccionesVista[0]['subcourse_id'] ?? 0);
if ($idSubcursoLista <= 0 && $listaLeccionesVista) {
    $idSubcursoLista = asegurar_subcurso_default($id);
}

$mostrarProgresoEstudiante = $usuario['role'] === 'student' && $matriculado;
$idsLeccionesCompletadas = $mostrarProgresoEstudiante ? obtener_ids_lecciones_completadas($id, (int) $usuario['id']) : [];
$totalLeccionesCurso = count($lecciones);
$progresoCurso = ($mostrarProgresoEstudiante && $totalLeccionesCurso > 0)
    ? (int) min(100, round((count($idsLeccionesCompletadas) / $totalLeccionesCurso) * 100))
    : 0;

$tareas = bd()->prepare('SELECT * FROM assignments WHERE course_id = ? ORDER BY due_date IS NULL, due_date, id');
$tareas->execute([$id]);
$tareas = $tareas->fetchAll();

$mySubmissions = [];
$allSubmissions = [];
if ($usuario['role'] === 'student') {
    $stmt = bd()->prepare(
        'SELECT s.*, g.score, g.feedback FROM submissions s
         LEFT JOIN grades g ON g.submission_id = s.id
         WHERE s.student_id = ? AND s.assignment_id IN (SELECT id FROM assignments WHERE course_id = ?)'
    );
    $stmt->execute([$usuario['id'], $id]);
    foreach ($stmt->fetchAll() as $row) {
        $mySubmissions[(int) $row['assignment_id']] = $row;
    }
}
if ($esPropietario) {
    $stmt = bd()->prepare(
        'SELECT s.*, u.name AS student_name, a.title AS assignment_title, a.max_score, g.score, g.feedback, g.id AS grade_id
         FROM submissions s
         JOIN users u ON u.id = s.student_id
         JOIN assignments a ON a.id = s.assignment_id
         LEFT JOIN grades g ON g.submission_id = s.id
         WHERE a.course_id = ?
         ORDER BY s.submitted_at DESC'
    );
    $stmt->execute([$id]);
    $allSubmissions = $stmt->fetchAll();
}

$topics = bd()->prepare(
    'SELECT t.*, u.name AS author_name,
            (SELECT COUNT(*) FROM forum_replies r WHERE r.topic_id = t.id) AS replies
     FROM forum_topics t
     JOIN users u ON u.id = t.author_id
     WHERE t.course_id = ?
     ORDER BY t.created_at DESC'
);
$topics->execute([$id]);
$topics = $topics->fetchAll();

$idTema = (int) ($_GET['tema'] ?? 0);
$currentTopic = null;
$replies = [];
if ($idTema) {
    $stmt = bd()->prepare(
        'SELECT t.*, u.name AS author_name FROM forum_topics t JOIN users u ON u.id = t.author_id WHERE t.id = ? AND t.course_id = ?'
    );
    $stmt->execute([$idTema, $id]);
    $currentTopic = $stmt->fetch() ?: null;
    if ($currentTopic) {
        $stmt = bd()->prepare(
            'SELECT r.*, u.name AS author_name, u.role AS author_role
             FROM forum_replies r JOIN users u ON u.id = r.author_id
             WHERE r.topic_id = ? ORDER BY r.created_at'
        );
        $stmt->execute([$idTema]);
        $replies = $stmt->fetchAll();
    }
}

$estudiantes = [];
$candidatosMatricula = [];
$puedeMatricularManual = puede_matricular_manual() && !esta_en_vista_estudiante();
$resumenSeguimientoLecciones = [];
$totalAlumnosActivos = 0;
if ($esDocenteAsignado) {
    $stmt = bd()->prepare(
        'SELECT e.*, u.name, u.email FROM enrollments e
         JOIN users u ON u.id = e.student_id
         WHERE e.course_id = ? AND e.status = "active" ORDER BY e.enrolled_at DESC'
    );
    $stmt->execute([$id]);
    $estudiantes = $stmt->fetchAll();
    if ($puedeMatricularManual && $pestaña === 'estudiantes') {
        $candidatosMatricula = estudiantes_disponibles_para_matricular($id);
    }
    foreach ($estudiantes as $st) {
        if (($st['status'] ?? '') === 'active') {
            $totalAlumnosActivos++;
        }
    }
    $resumenSeguimientoLecciones = resumen_seguimiento_lecciones_curso($id);
}

$tituloPagina = $curso['title'];
require_once __DIR__ . '/includes/encabezado.php';
?>

<div class="row g-4 mb-4 course-hero align-items-stretch">
    <div class="col-12 course-hero-side">
        <div class="panel course-intro-panel">
            <div class="panel-body">
                <div class="d-flex align-items-center gap-2 mb-2 flex-wrap">
                    <span class="badge text-bg-light border"><?= escapar($curso['code']) ?></span>
                    <?php if ($curso['category_name']): ?><span class="badge bg-secondary"><?= escapar($curso['category_name']) ?></span><?php endif; ?>
                </div>
                <h1 class="h4 mb-3"><?= escapar($curso['title']) ?></h1>

                <div class="d-flex gap-2 flex-wrap mb-3">
                    <?php if ($esPropietario): ?>
                        <a href="<?= URL_APP ?>/curso-formulario.php?id=<?= $id ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-pencil me-1"></i> Editar</a>
                        <?php if ($puedeEliminar): ?>
                        <form method="post" class="d-inline" onsubmit="return confirm('¿Eliminar este curso y todo su contenido?');">
                            <?= campo_csrf() ?>
                            <input type="hidden" name="accion" value="eliminar_curso">
                            <button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash me-1"></i> Eliminar</button>
                        </form>
                        <?php endif; ?>
                    <?php endif; ?>
                    <a href="<?= URL_APP ?>/<?= $vistaPrevia ? 'catalogo.php' : 'cursos.php' ?>" class="btn btn-sm btn-outline-secondary">Volver</a>
                </div>

                <?php if ($mostrarProgresoEstudiante && $lecciones): ?>
                <div class="course-progress-block">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                        <span class="fw-semibold"><i class="bi bi-graph-up me-1"></i> Tu progreso</span>
                        <span class="badge bg-success"><?= $progresoCurso ?>%</span>
                    </div>
                    <div class="progress" style="height: 10px;">
                        <div class="progress-bar bg-success" style="width: <?= $progresoCurso ?>%"></div>
                    </div>
                    <p class="small text-muted mb-0 mt-2">
                        <?= count($idsLeccionesCompletadas) ?> de <?= count($lecciones) ?> lecciones completadas.
                    </p>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($esPropietario): ?>
        <div class="panel mt-4">
            <div class="panel-body">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                    <span class="fw-semibold">Inscripción:</span>
                    <?= insignia_metodo_inscripcion($curso['enrollment_type'] ?? 'public') ?>
                    <a href="<?= URL_APP ?>/curso-formulario.php?id=<?= $id ?>" class="btn btn-sm btn-outline-primary">Configurar</a>
                </div>
                <?php if (($curso['enrollment_type'] ?? '') === 'url'): ?>
                    <?php $urlInscripcion = url_inscripcion_curso($curso); ?>
                    <label class="form-label small mb-1">Enlace de inscripción automática</label>
                    <div class="input-group input-group-sm">
                        <input type="text" class="form-control" value="<?= escapar($urlInscripcion) ?>" readonly id="url-inscripcion-curso">
                        <button type="button" class="btn btn-outline-secondary" onclick="navigator.clipboard.writeText(document.getElementById('url-inscripcion-curso').value)" title="Copiar"><i class="bi bi-clipboard"></i></button>
                    </div>
                <?php elseif (($curso['enrollment_type'] ?? '') === 'password'): ?>
                    <p class="small text-muted mb-0">Los estudiantes ven el curso, pero deben ingresar la contraseña para inscribirse.</p>
                <?php else: ?>
                    <p class="small text-muted mb-0">Visible en el catálogo. Cualquier estudiante puede inscribirse.</p>
                <?php endif; ?>
                <?php if (!empty($curso['enrollment_deadline'])): ?>
                    <p class="small text-muted mb-0 mt-2">
                        <i class="bi bi-calendar-event me-1"></i>
                        Inscripción disponible hasta el <?= formatear_fecha($curso['enrollment_deadline']) ?>
                        <?php if (!inscripcion_abierta($curso)): ?>
                            <span class="badge bg-secondary ms-1">Plazo vencido</span>
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <div class="col-12 course-hero-main">
        <div class="panel h-100">
            <div class="panel-header"><h2 class="mb-0">Descripción</h2></div>
            <div class="panel-body content-html">
                <?php if (trim($curso['description'] ?? '') !== ''): ?>
                    <?= $curso['description'] ?>
                <?php else: ?>
                    <p class="text-muted mb-0">Este curso aún no tiene una descripción larga.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php if ($vistaPrevia): ?>
<?php $tipoInscripcion = $curso['enrollment_type'] ?? 'public'; ?>
<div class="panel mb-4">
    <div class="panel-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <?= insignia_metodo_inscripcion($tipoInscripcion) ?>
            <?php if (!inscripcion_abierta($curso)): ?>
                <span class="badge bg-secondary">Inscripción cerrada</span>
            <?php endif; ?>
        </div>
        <?php if ($tipoInscripcion === 'url'): ?>
            <p class="mb-0">Este curso es privado. Puedes ver la información, pero no tienes acceso al contenido. Para inscribirte necesitas el enlace de inscripción.</p>
        <?php elseif ($tipoInscripcion === 'password'): ?>
            <p>Puedes ver la información del curso. Para acceder al contenido, inscríbete con la contraseña.</p>
            <?php if (inscripcion_abierta($curso)): ?>
            <form method="post" class="mt-3" style="max-width: 360px;">
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="inscribirme">
                <div class="mb-2">
                    <input type="password" name="clave_inscripcion" class="form-control" placeholder="Contraseña de inscripción" required>
                </div>
                <button type="submit" class="btn btn-primary"><i class="bi bi-key me-1"></i> Inscribirme</button>
            </form>
            <?php endif; ?>
        <?php else: ?>
            <p>Inscríbete para acceder a lecciones, tareas y foro.</p>
            <?php if (inscripcion_abierta($curso)): ?>
            <form method="post">
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="inscribirme">
                <button type="submit" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i> Inscribirme</button>
            </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<?php require_once __DIR__ . '/includes/pie.php'; return; ?>
<?php endif; ?>

<?php if (!empty($curso['document_path'])): ?>
<div class="panel mb-4">
    <div class="panel-body">
        <?= renderizar_vista_previa_documento($curso['document_path'], 'Material del curso') ?>
    </div>
</div>
<?php endif; ?>

<ul class="nav nav-pills gap-2 mb-4 flex-wrap">
    <?php
    $pestañas = [
        'lecciones' => ['Lecciones', 'bi-book'],
        'tareas' => ['Tareas', 'bi-clipboard-check'],
        'foro' => ['Foro', 'bi-chat-dots'],
    ];
    if ($esPropietario) {
        $pestañas['estudiantes'] = ['Estudiantes', 'bi-people'];
        $pestañas['asistencia'] = ['Asistencia', 'bi-calendar-check'];
    }
    if ($esDocenteAsignado) {
        $pestañas['asistencia-sesion'] = ['Asistencia por sesión', 'bi-camera-video'];
    }
    foreach ($pestañas as $key => [$label, $icon]):
    ?>
    <li class="nav-item">
        <a class="nav-link <?= $pestaña === $key ? 'active' : '' ?>" href="?id=<?= $id ?>&pestaña=<?= $key ?>">
            <i class="bi <?= $icon ?> me-1"></i><?= $label ?>
        </a>
    </li>
    <?php endforeach; ?>
</ul>

<?php if ($pestaña === 'lecciones'): ?>
<div class="row g-4">
    <div class="col-12">
        <div class="panel">
            <div class="panel-header">
                <h2>Contenido del curso</h2>
                <?php if ($esPropietario): ?>
                <div class="d-flex gap-2 flex-wrap">
                    <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#modalNuevoModulo">
                        <i class="bi bi-folder-plus me-1"></i> Nuevo módulo
                    </button>
                    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#modalNuevaLeccion">
                        <i class="bi bi-plus-lg me-1"></i> Nueva lección
                    </button>
                </div>
                <?php endif; ?>
            </div>
            <div class="panel-body">
                <?php if (!$lecciones && !$subcursos): ?>
                    <div class="empty-state"><i class="bi bi-journal"></i><p class="mb-0">Aún no hay contenido.<?= $esPropietario ? ' Agrega un módulo o una lección.' : '' ?></p></div>
                <?php else: ?>
                    <?php if ($mostrarSubcursos): ?>
                    <div class="mb-3 course-materia-field">
                        <label class="form-label fw-semibold mb-1" for="selector-materia">Módulo</label>
                        <select id="selector-materia" class="form-select course-materia-select" data-course-id="<?= $id ?>">
                            <?php foreach ($subcursos as $subcurso): ?>
                                <?php $idSub = (int) $subcurso['id']; ?>
                                <option value="<?= $idSub ?>" <?= $idModuloActivo === $idSub ? 'selected' : '' ?>>
                                    <?= escapar($subcurso['title']) ?><?= !empty($subcurso['teacher_name']) ? ' · ' . escapar($subcurso['teacher_name']) : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($subcursoActivo && !empty($subcursoActivo['teacher_name'])): ?>
                            <div class="small text-muted mt-2"><i class="bi bi-person me-1"></i>Docente: <?= escapar($subcursoActivo['teacher_name']) ?></div>
                        <?php endif; ?>
                    </div>
                    <?php elseif ($subcursoActivo && !empty($subcursoActivo['teacher_name'])): ?>
                    <div class="small text-muted mb-3"><i class="bi bi-person me-1"></i>Docente: <?= escapar($subcursoActivo['teacher_name']) ?></div>
                    <?php endif; ?>

                    <?php if ($esPropietario && $subcursoActivo): ?>
                    <div class="d-flex justify-content-end gap-2 flex-wrap mb-3">
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#modalEditarModulo">
                            <i class="bi bi-pencil me-1"></i> Editar módulo
                        </button>
                        <?php if ($puedeEliminar): ?>
                        <form method="post" class="d-inline" onsubmit="return confirm('¿Eliminar este módulo y todas sus lecciones?');">
                            <?= campo_csrf() ?>
                            <input type="hidden" name="accion" value="eliminar_subcurso">
                            <input type="hidden" name="subcourse_id" value="<?= (int) $subcursoActivo['id'] ?>">
                            <button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash me-1"></i> Eliminar módulo</button>
                        </form>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!$listaLeccionesVista && $mostrarSubcursos): ?>
                        <div class="empty-state py-4"><i class="bi bi-journal"></i><p class="mb-0">Este módulo aún no tiene lecciones.</p></div>
                    <?php elseif ($listaLeccionesVista): ?>
                        <?php if ($esPropietario): ?>
                        <p class="small text-muted mb-2"><i class="bi bi-arrows-move me-1"></i>Arrastra las lecciones para cambiar el orden.</p>
                        <?php endif; ?>
                        <div id="lista-lecciones-ordenables"
                             class="lesson-sortable-list"
                             data-sortable="<?= $esPropietario ? '1' : '0' ?>"
                             data-course-id="<?= $id ?>"
                             data-subcourse-id="<?= $idSubcursoLista ?>"
                             data-csrf="<?= escapar(token_csrf()) ?>"
                             data-url="<?= escapar(URL_APP . '/curso.php?id=' . $id) ?>">
                            <?php foreach ($listaLeccionesVista as $i => $lesson): ?>
                                <?php
                                $leccionCompletada = in_array((int) $lesson['id'], $idsLeccionesCompletadas, true);
                                $datosLeccion = datos_leccion_lista($lesson);
                                ?>
                                <div class="lesson-item" data-lesson-id="<?= (int) $lesson['id'] ?>">
                                    <div class="d-flex align-items-center gap-2 min-w-0 flex-grow-1">
                                        <?php if ($esPropietario): ?>
                                        <span class="lesson-drag-handle" title="Arrastrar para reordenar"><i class="bi bi-grip-vertical"></i></span>
                                        <?php endif; ?>
                                        <span class="badge bg-light text-dark border lesson-order-badge"><?= $i + 1 ?></span>
                                        <div class="min-w-0 flex-grow-1 d-flex align-items-center gap-2 flex-wrap">
                                            <strong class="text-truncate"><?= escapar($datosLeccion['titulo']) ?></strong>
                                            <?php if ($datosLeccion['fecha'] !== ''): ?>
                                                <span class="text-muted flex-shrink-0">-</span>
                                                <span class="small text-muted flex-shrink-0"><i class="bi bi-calendar-event me-1"></i><?= escapar($datosLeccion['fecha']) ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <?php if ($mostrarProgresoEstudiante): ?>
                                            <span class="badge <?= $leccionCompletada ? 'bg-success' : 'bg-secondary' ?> ms-1 flex-shrink-0">
                                                <?= $leccionCompletada ? '100%' : '0%' ?>
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($esDocenteAsignado): ?>
                                            <?php
                                            $resSeg = $resumenSeguimientoLecciones[(int) $lesson['id']] ?? ['completadas' => 0, 'diez_minutos' => 0];
                                            ?>
                                            <span class="small text-muted ms-1 flex-shrink-0">
                                                <?= (int) $resSeg['diez_minutos'] ?>/<?= $totalAlumnosActivos ?> con 10 min
                                                · <?= (int) $resSeg['completadas'] ?> completaron
                                            </span>
                                        <?php endif; ?>
                                        <?php if (!empty($lesson['attachment'])): ?>
                                            <span class="badge bg-light text-dark border ms-1 flex-shrink-0"><i class="bi bi-paperclip"></i> Documento</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="d-flex gap-2 flex-shrink-0">
                                        <a href="<?= URL_APP ?>/leccion.php?id=<?= (int) $lesson['id'] ?>" class="btn btn-sm btn-primary">Ver</a>
                                        <?php if ($esPropietario): ?>
                                        <a href="<?= URL_APP ?>/leccion-formulario.php?id=<?= (int) $lesson['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Editar"><i class="bi bi-pencil"></i></a>
                                        <?php if ($puedeEliminar): ?>
                                        <form method="post" onsubmit="return confirm('¿Eliminar lección?');">
                                            <?= campo_csrf() ?>
                                            <input type="hidden" name="accion" value="eliminar_leccion">
                                            <input type="hidden" name="lesson_id" value="<?= (int) $lesson['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash"></i></button>
                                        </form>
                                        <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php if ($esPropietario): ?>
<div class="modal fade" id="modalNuevoModulo" tabindex="-1" aria-labelledby="tituloNuevoModulo" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="post">
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="agregar_subcurso">
                <div class="modal-header">
                    <h2 class="modal-title h5" id="tituloNuevoModulo">Nuevo módulo</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Título</label>
                        <input type="text" name="title" class="form-control" placeholder="Ej. Módulo 1, Semana 2..." required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Docente</label>
                        <select name="teacher_id" class="form-select">
                            <option value="">Sin docente asignado</option>
                            <?php foreach ($docentes as $docente): ?>
                                <option value="<?= (int) $docente['id'] ?>" <?= (int) $docente['id'] === (int) $usuario['id'] ? 'selected' : '' ?>><?= escapar($docente['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-0">
                        <label class="form-label">Orden</label>
                        <input type="number" name="sort_order" class="form-control" value="<?= count($subcursos) + 1 ?>" min="1">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button class="btn btn-primary" type="submit">Crear módulo</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if ($subcursoActivo): ?>
<div class="modal fade" id="modalEditarModulo" tabindex="-1" aria-labelledby="tituloEditarModulo" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="post">
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="editar_subcurso">
                <input type="hidden" name="subcourse_id" value="<?= $idModuloActivo ?>">
                <div class="modal-header">
                    <h2 class="modal-title h5" id="tituloEditarModulo">Editar módulo</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Título</label>
                        <input type="text" name="title" class="form-control" value="<?= escapar($subcursoActivo['title']) ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Docente</label>
                        <select name="teacher_id" class="form-select">
                            <option value="">Sin docente asignado</option>
                            <?php foreach ($docentes as $docente): ?>
                                <option value="<?= (int) $docente['id'] ?>" <?= (int) ($subcursoActivo['teacher_id'] ?? 0) === (int) $docente['id'] ? 'selected' : '' ?>><?= escapar($docente['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-0">
                        <label class="form-label">Orden</label>
                        <input type="number" name="sort_order" class="form-control" value="<?= (int) $subcursoActivo['sort_order'] ?>" min="1">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button class="btn btn-primary" type="submit">Guardar cambios</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="modal fade" id="modalNuevaLeccion" tabindex="-1" aria-labelledby="tituloNuevaLeccion" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <form method="post" enctype="multipart/form-data" class="modal-content">
            <?= campo_csrf() ?>
            <input type="hidden" name="accion" value="agregar_leccion">
            <div class="modal-header">
                <h2 class="modal-title h5" id="tituloNuevaLeccion">Nueva lección</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <?php if ($mostrarSubcursos): ?>
                <div class="mb-3">
                    <label class="form-label">Módulo</label>
                    <select name="subcourse_id" class="form-select" required>
                        <?php foreach ($subcursos as $subcurso): ?>
                            <option value="<?= (int) $subcurso['id'] ?>" <?= $idModuloActivo === (int) $subcurso['id'] ? 'selected' : '' ?>>
                                <?= escapar($subcurso['title']) ?><?= !empty($subcurso['teacher_name']) ? ' · ' . escapar($subcurso['teacher_name']) : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php elseif ($subcursos): ?>
                    <input type="hidden" name="subcourse_id" value="<?= (int) $subcursos[0]['id'] ?>">
                <?php endif; ?>
                <div class="row g-3 mb-3">
                    <div class="col-md-8">
                        <label class="form-label">Título</label>
                        <input type="text" name="title" class="form-control" required id="nuevo-leccion-titulo">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Fecha de la sesión</label>
                        <input type="date" name="lesson_date" class="form-control" id="nuevo-leccion-fecha">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Contenido (HTML permitido)</label>
                    <textarea name="content" class="form-control" rows="5"></textarea>
                </div>
                <div class="mb-3">
                    <label class="form-label">URL de video (opcional)</label>
                    <input type="url" name="video_url" class="form-control" placeholder="https://...">
                </div>
                <div class="mb-0">
                    <label class="form-label">Documento (opcional)</label>
                    <input type="file" name="documento" class="form-control" accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.png,.jpg,.jpeg,.gif,.webp,.txt">
                    <small class="text-muted">PDF, Word, Excel, PowerPoint, imágenes o texto. Se podrá previsualizar al abrir la lección.</small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button class="btn btn-primary" type="submit">Agregar lección</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($esPropietario): ?>
<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js"></script>
<script src="<?= URL_APP ?>/assets/js/lecciones-orden.js"></script>
<?php endif; ?>
<?php if ($mostrarSubcursos): ?>
<script src="<?= URL_APP ?>/assets/js/materia-select.js"></script>
<?php endif; ?>

<?php elseif ($pestaña === 'tareas'): ?>
<div class="row g-4">
    <div class="col-lg-<?= $esPropietario ? '7' : '12' ?>">
        <div class="panel mb-4">
            <div class="panel-header"><h2>Tareas</h2></div>
            <div class="panel-body">
                <?php if (!$tareas): ?>
                    <div class="empty-state"><i class="bi bi-clipboard"></i><p class="mb-0">No hay tareas.</p></div>
                <?php else: ?>
                    <?php foreach ($tareas as $asg): ?>
                        <?php
                        $sub = $mySubmissions[(int) $asg['id']] ?? null;
                        $permiteSubida = !empty($asg['allow_upload']);
                        ?>
                        <div class="assignment-item flex-column align-items-stretch">
                            <div class="d-flex justify-content-between gap-2 flex-wrap">
                                <div>
                                    <strong><?= escapar($asg['title']) ?></strong>
                                    <div class="small text-muted">
                                        Máx. <?= number_format((float) $asg['max_score'], 0) ?> pts
                                        <?php if ($asg['due_date']): ?> · Vence <?= formatear_fecha($asg['due_date'], true) ?><?php endif; ?>
                                        · <?= $permiteSubida ? 'Subida habilitada' : 'Sin subida de archivos' ?>
                                    </div>
                                </div>
                                <div class="d-flex gap-2 align-items-start flex-wrap">
                                    <?php if ($esPropietario): ?>
                                    <form method="post">
                                        <?= campo_csrf() ?>
                                        <input type="hidden" name="accion" value="toggle_subida_tarea">
                                        <input type="hidden" name="assignment_id" value="<?= (int) $asg['id'] ?>">
                                        <button class="btn btn-sm <?= $permiteSubida ? 'btn-success' : 'btn-outline-secondary' ?>" type="submit">
                                            <i class="bi bi-upload"></i>
                                            <?= $permiteSubida ? 'Subida activa' : 'Habilitar subida' ?>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    <?php if ($esPropietario && $puedeEliminar): ?>
                                    <form method="post" onsubmit="return confirm('¿Eliminar tarea?');">
                                        <?= campo_csrf() ?>
                                        <input type="hidden" name="accion" value="eliminar_tarea">
                                        <input type="hidden" name="assignment_id" value="<?= (int) $asg['id'] ?>">
                                        <button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash"></i></button>
                                    </form>
                                    <?php elseif ($sub): ?>
                                        <span class="badge <?= isset($sub['score']) ? 'bg-success' : 'bg-warning text-dark' ?>">
                                            <?= isset($sub['score']) ? 'Nota: ' . $sub['score'] : 'Entregado' ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if ($asg['description']): ?><p class="small mb-2 mt-2"><?= texto_con_enlaces($asg['description']) ?></p><?php endif; ?>

                            <?php if ($matriculado && !$esPropietario): ?>
                                <?php if ($sub && isset($sub['feedback']) && $sub['feedback']): ?>
                                    <div class="alert alert-info py-2 small mb-2">Feedback: <?= escapar($sub['feedback']) ?></div>
                                <?php endif; ?>
                                <form method="post" enctype="multipart/form-data" class="border-top pt-3 mt-1">
                                    <?= campo_csrf() ?>
                                    <input type="hidden" name="accion" value="entregar_tarea">
                                    <input type="hidden" name="assignment_id" value="<?= (int) $asg['id'] ?>">
                                    <div class="mb-2">
                                        <label class="form-label small">Tu respuesta</label>
                                        <textarea name="content" class="form-control form-control-sm" rows="3"><?= escapar($sub['content'] ?? '') ?></textarea>
                                    </div>
                                    <?php if ($permiteSubida): ?>
                                    <div class="mb-2">
                                        <label class="form-label small">Archivo (opcional)</label>
                                        <input type="file" name="file" class="form-control form-control-sm">
                                        <?php if (!empty($sub['file_path'])): ?>
                                            <small class="text-muted">Archivo actual: <a href="<?= URL_APP ?>/subidas/<?= escapar($sub['file_path']) ?>" target="_blank">Descargar</a></small>
                                        <?php endif; ?>
                                    </div>
                                    <?php elseif (!empty($sub['file_path'])): ?>
                                        <div class="mb-2">
                                            <small class="text-muted">Archivo adjunto: <a href="<?= URL_APP ?>/subidas/<?= escapar($sub['file_path']) ?>" target="_blank">Descargar</a></small>
                                        </div>
                                    <?php endif; ?>
                                    <button class="btn btn-sm btn-primary" type="submit"><?= $sub ? 'Actualizar entrega' : 'Enviar entrega' ?></button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($esPropietario && $allSubmissions): ?>
        <div class="panel">
            <div class="panel-header"><h2>Entregas recibidas</h2></div>
            <div class="panel-body">
                <?php foreach ($allSubmissions as $sub): ?>
                <div class="assignment-item flex-column align-items-stretch">
                    <div class="d-flex justify-content-between flex-wrap gap-2">
                        <div>
                            <strong><?= escapar($sub['student_name']) ?></strong> · <?= escapar($sub['assignment_title']) ?>
                            <div class="small text-muted">Enviado <?= formatear_fecha($sub['submitted_at'], true) ?></div>
                        </div>
                        <?php if ($sub['score'] !== null): ?>
                            <span class="badge bg-success"><?= escapar($sub['score']) ?> / <?= escapar($sub['max_score']) ?></span>
                        <?php else: ?>
                            <span class="badge bg-warning text-dark">Sin calificar</span>
                        <?php endif; ?>
                    </div>
                    <?php if ($sub['content']): ?><p class="small mt-2 mb-1"><?= nl2br(escapar($sub['content'])) ?></p><?php endif; ?>
                    <?php if ($sub['file_path']): ?>
                        <a class="small" href="<?= URL_APP ?>/subidas/<?= escapar($sub['file_path']) ?>" target="_blank"><i class="bi bi-paperclip"></i> Archivo adjunto</a>
                    <?php endif; ?>
                    <form method="post" class="row g-2 mt-2 align-items-end">
                        <?= campo_csrf() ?>
                        <input type="hidden" name="accion" value="calificar_entrega">
                        <input type="hidden" name="submission_id" value="<?= (int) $sub['id'] ?>">
                        <div class="col-md-3">
                            <label class="form-label small">Nota (máx <?= escapar($sub['max_score']) ?>)</label>
                            <input type="number" step="0.01" name="score" class="form-control form-control-sm" value="<?= escapar($sub['score'] ?? '') ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small">Feedback</label>
                            <input type="text" name="feedback" class="form-control form-control-sm" value="<?= escapar($sub['feedback'] ?? '') ?>">
                        </div>
                        <div class="col-md-3">
                            <button class="btn btn-sm btn-primary w-100" type="submit">Calificar</button>
                        </div>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($esPropietario): ?>
    <div class="col-lg-5">
        <div class="panel">
            <div class="panel-header"><h2>Nueva tarea</h2></div>
            <div class="panel-body">
                <form method="post">
                    <?= campo_csrf() ?>
                    <input type="hidden" name="accion" value="agregar_tarea">
                    <div class="mb-3">
                        <label class="form-label">Título</label>
                        <input type="text" name="title" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Descripción</label>
                        <textarea name="description" class="form-control" rows="4"></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Fecha límite</label>
                        <input type="datetime-local" name="due_date" class="form-control">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Puntaje máximo</label>
                        <input type="number" name="max_score" class="form-control" value="100" step="0.01">
                    </div>
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" name="allow_upload" value="1" id="allow_upload_tarea">
                        <label class="form-check-label" for="allow_upload_tarea">Habilitar subida de archivos</label>
                    </div>
                    <button class="btn btn-primary w-100" type="submit">Crear tarea</button>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php elseif ($pestaña === 'foro'): ?>
<div class="row g-4">
    <div class="col-lg-7">
        <?php if ($currentTopic): ?>
            <div class="panel mb-3">
                <div class="panel-header">
                    <h2><?= escapar($currentTopic['title']) ?></h2>
                    <a href="?id=<?= $id ?>&pestaña=foro" class="btn btn-sm btn-outline-secondary">Volver</a>
                </div>
                <div class="panel-body">
                    <div class="mb-3 pb-3 border-bottom">
                        <div class="small text-muted mb-2"><?= escapar($currentTopic['author_name']) ?> · <?= formatear_fecha($currentTopic['created_at'], true) ?></div>
                        <p class="mb-0"><?= nl2br(escapar($currentTopic['body'])) ?></p>
                    </div>
                    <?php foreach ($replies as $reply): ?>
                        <div class="mb-3 pb-3 border-bottom">
                            <div class="d-flex justify-content-between">
                                <strong><?= escapar($reply['author_name']) ?></strong>
                                <small class="text-muted"><?= formatear_fecha($reply['created_at'], true) ?></small>
                            </div>
                            <div class="mb-1"><?= insignia_rol($reply['author_role']) ?></div>
                            <p class="mb-0 small"><?= nl2br(escapar($reply['body'])) ?></p>
                        </div>
                    <?php endforeach; ?>
                    <form method="post" class="mt-3">
                        <?= campo_csrf() ?>
                        <input type="hidden" name="accion" value="agregar_respuesta">
                        <input type="hidden" name="topic_id" value="<?= (int) $currentTopic['id'] ?>">
                        <label class="form-label">Tu respuesta</label>
                        <textarea name="body" class="form-control mb-2" rows="3" required></textarea>
                        <button class="btn btn-primary" type="submit">Responder</button>
                    </form>
                </div>
            </div>
        <?php else: ?>
            <div class="panel">
                <div class="panel-header"><h2>Temas del foro</h2></div>
                <div class="panel-body">
                    <?php if (!$topics): ?>
                        <div class="empty-state"><i class="bi bi-chat"></i><p class="mb-0">No hay temas aún.</p></div>
                    <?php else: ?>
                        <?php foreach ($topics as $topic): ?>
                            <a href="?id=<?= $id ?>&pestaña=foro&tema=<?= (int) $topic['id'] ?>" class="forum-item text-decoration-none text-dark">
                                <div>
                                    <strong><?= escapar($topic['title']) ?></strong>
                                    <div class="small text-muted"><?= escapar($topic['author_name']) ?> · <?= formatear_fecha($topic['created_at']) ?> · <?= (int) $topic['replies'] ?> respuestas</div>
                                </div>
                                <i class="bi bi-chevron-right text-muted"></i>
                            </a>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
    <div class="col-lg-5">
        <div class="panel">
            <div class="panel-header"><h2>Nuevo tema</h2></div>
            <div class="panel-body">
                <form method="post">
                    <?= campo_csrf() ?>
                    <input type="hidden" name="accion" value="agregar_tema">
                    <div class="mb-3">
                        <label class="form-label">Título</label>
                        <input type="text" name="title" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Mensaje</label>
                        <textarea name="body" class="form-control" rows="4" required></textarea>
                    </div>
                    <button class="btn btn-primary w-100" type="submit">Publicar</button>
                </form>
            </div>
        </div>
    </div>
</div>

<?php elseif ($pestaña === 'asistencia' && $esPropietario): ?>
<?php require __DIR__ . '/includes/pagina-asistencia-curso.php'; ?>

<?php elseif ($pestaña === 'asistencia-sesion' && $esDocenteAsignado): ?>
<?php require __DIR__ . '/includes/pagina-asistencia-sesion.php'; ?>

<?php elseif ($pestaña === 'estudiantes' && $esPropietario): ?>
<div class="panel">
    <div class="panel-header">
        <h2>Estudiantes inscritos (<?= count($estudiantes) ?>)</h2>
        <?php if ($puedeMatricularManual): ?>
        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#modalMatricularEstudiante">
            <i class="bi bi-person-plus me-1"></i> Matricular manualmente
        </button>
        <?php endif; ?>
    </div>
    <div class="panel-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Nombre</th>
                        <th>Correo</th>
                        <th>Estado</th>
                        <th>Inscrito</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$estudiantes): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">Sin estudiantes inscritos.<?php if ($puedeMatricularManual): ?> Puedes matricularlos manualmente.<?php endif; ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($estudiantes as $st): ?>
                    <tr>
                        <td><?= escapar($st['name']) ?></td>
                        <td><?= escapar($st['email']) ?></td>
                        <td><?= insignia_estado($st['status']) ?></td>
                        <td><?= formatear_fecha($st['enrolled_at']) ?></td>
                        <td class="text-end">
                            <?php if ($st['status'] === 'active'): ?>
                            <form method="post" class="d-inline" onsubmit="return confirm('¿Retirar estudiante?');">
                                <?= campo_csrf() ?>
                                <input type="hidden" name="accion" value="retirar_estudiante">
                                <input type="hidden" name="id_estudiante" value="<?= (int) $st['student_id'] ?>">
                                <button class="btn btn-sm btn-outline-danger" type="submit">Retirar</button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php if ($puedeMatricularManual): ?>
<div class="modal fade" id="modalMatricularEstudiante" tabindex="-1" aria-labelledby="tituloMatricularEstudiante" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-matricula">
        <div class="modal-content">
            <form method="post">
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="matricular_estudiante">
                <div class="modal-header">
                    <h2 class="modal-title h5" id="tituloMatricularEstudiante">Matricular estudiantes</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body">
                    <?php if (!$candidatosMatricula): ?>
                        <p class="text-muted mb-0">No hay estudiantes activos disponibles. Todos ya están matriculados o no hay cuentas de estudiante.</p>
                    <?php else: ?>
                        <p class="small text-muted">Estas personas aún no están inscritas. Escribe para filtrar y marca las que quieras matricular.</p>
                        <label class="form-label" for="filtro-matricula">Buscar</label>
                        <input type="search" class="form-control mb-2" id="filtro-matricula" placeholder="Nombre o correo" autocomplete="off" aria-controls="resultados-matricula">
                        <div id="resultados-matricula" class="matricula-resultados">
                            <?php foreach ($candidatosMatricula as $candidato): ?>
                            <label class="matricula-opcion" data-busqueda="<?= escapar(mb_strtolower($candidato['name'] . ' ' . $candidato['email'], 'UTF-8')) ?>">
                                <input type="checkbox" name="id_estudiante[]" value="<?= (int) $candidato['id'] ?>">
                                <span>
                                    <span class="nombre"><?= escapar($candidato['name']) ?></span>
                                    <span class="correo"><?= escapar($candidato['email']) ?></span>
                                </span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <p id="matricula-vacio" class="matricula-vacio mt-2 mb-0" hidden>No hay coincidencias.</p>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <?php if ($candidatosMatricula): ?>
                    <button class="btn btn-primary" type="submit" id="boton-matricular" disabled>Matricular</button>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
(function () {
    const entrada = document.getElementById('filtro-matricula');
    const resultados = document.getElementById('resultados-matricula');
    const vacio = document.getElementById('matricula-vacio');
    const boton = document.getElementById('boton-matricular');
    if (!entrada || !resultados || !boton) return;

    const opciones = Array.from(resultados.querySelectorAll('.matricula-opcion'));

    function actualizarBoton() {
        const marcados = opciones.filter(function (opcion) {
            return opcion.querySelector('input').checked;
        }).length;
        boton.disabled = marcados === 0;
        boton.textContent = marcados > 0 ? 'Matricular (' + marcados + ')' : 'Matricular';
    }

    entrada.addEventListener('input', function () {
        const consulta = entrada.value.trim().toLowerCase();
        let visibles = 0;
        opciones.forEach(function (opcion) {
            const coincide = consulta === '' || (opcion.dataset.busqueda || '').includes(consulta);
            opcion.hidden = !coincide;
            if (coincide) visibles++;
        });
        if (vacio) vacio.hidden = visibles > 0;
    });

    resultados.addEventListener('change', actualizarBoton);
    actualizarBoton();
})();
</script>
<?php endif; ?>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/pie.php'; ?>
