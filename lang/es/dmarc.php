<?php

// Mail health: DMARC reports of mail sent as cluk.live.
return [
    'title' => 'Salud del correo',
    'intro' => 'Los proveedores (Google, Microsoft, Yahoo…) informan cada día qué servidores enviaron correo como :domain y si pasó los controles SPF y DKIM. La plataforma lee estos informes DMARC y solo avisa a los administradores cuando algo falla. Últimos 30 días.',
    'kpi' => [
        'mails' => 'Correos informados',
        'reports' => '{1} de :n informe|[0,*] de :n informes',
        'passed' => 'Correctos',
        'passed_hint' => 'SPF o DKIM en orden',
        'failing' => 'Servidores con fallos',
        'failing_hint' => 'envían como CLUK sin pasar',
    ],
    'setting' => [
        'title' => 'Ajuste DMARC (DNS)',
        'none' => 'No se encontró ningún registro DMARC.',
        'change' => 'Los informes todavía van a otra dirección. Cambia el registro DMARC en one.com para que lleguen a la plataforma (:mailbox):',
        'ok' => 'Los informes llegan a la plataforma (:mailbox).',
    ],
    'last' => 'Último informe leído: :when',
    'none_yet' => 'Todavía no se ha leído ningún informe.',
    'failing' => [
        'title' => 'Servidores que fallaron',
        'hint' => 'Estos servidores enviaron correo como cluk.live que no pasó SPF ni DKIM. Un servicio que usas para enviar como cluk.live (facturación, herramienta de boletines, formulario web) debe añadirse a los ajustes SPF/DKIM. Un servidor que no reconoces puede ser alguien que se hace pasar por CLUK; con p=none esos correos siguen entregándose. El correo reenviado por un destinatario también falla a veces: cifras pequeñas son normales.',
        'server' => 'Servidor',
        'mails' => 'Correos',
        'reported_by' => 'Informado por',
        'none' => 'Todo lo enviado como cluk.live es correcto.',
    ],
    'by_org' => 'Por proveedor',
    'mail' => [
        'subject' => 'Correo enviado como cluk.live no pasó los controles',
        'intro' => 'Los proveedores informan de correo como cluk.live desde estos servidores sin SPF ni DKIM válido (últimos 7 días):',
        'count' => '{1} :n correo|[0,*] :n correos',
        'what' => '¿Es un servicio que usas para enviar como cluk.live (facturación, herramienta de boletines…)? Entonces hay que añadirlo a los ajustes SPF/DKIM. ¿No lo reconoces? Puede que alguien se haga pasar por CLUK.',
        'button' => 'Abrir Salud del correo',
    ],
];
