<?php

// Mails that could not be delivered: the cause and what the account owner should check.
return [
    'causes' => [
        'unknown_mailbox' => 'El buzón no existe (o ya no existe).',
        'unknown_domain' => 'La parte después de la @ no existe o no recibe correo.',
        'mailbox_full' => 'Su buzón está lleno.',
        'refused' => 'Su servidor rechazó nuestro correo (filtro de spam o reglas).',
        'too_big' => 'El correo era demasiado grande para su servidor.',
        'invalid' => 'No es una dirección de correo válida.',
        'other' => 'No se pudo entregar el correo.',
    ],
    'todo' => [
        'unknown_mailbox' => 'Revisa la ortografía. ¿La persona dejó la empresa? Pide la nueva dirección al cliente y cámbiala en la ficha, o elimina el contacto.',
        'unknown_domain' => 'Revisa la parte después de la @ por si hay un error. ¿La empresa cambió de nombre o de web? Pide la dirección correcta al cliente y cámbiala en la ficha.',
        'mailbox_full' => 'La dirección en sí está bien. Avisa al cliente de que su buzón está lleno y pulsa Desbloquear en la ficha dentro de unos días.',
        'refused' => 'La dirección probablemente es correcta. Pide al cliente (o a su informático) que acepte correos de cluk.live y luego pulsa Desbloquear en la ficha.',
        'too_big' => 'La dirección está bien: pulsa Desbloquear en la ficha. Para archivos grandes, envía mejor un enlace de descarga.',
        'invalid' => 'Corrige la dirección en la ficha (un error, un espacio, dos direcciones en un campo…).',
        'other' => 'Comprueba la dirección con el cliente y cámbiala en la ficha, o pulsa Desbloquear si es correcta.',
    ],
    'why' => 'Por qué:',
    'check' => 'A revisar:',
    'mail_was' => 'El correo era: «:subject»',
    'mail' => [
        'subject' => '{1} No se pudo entregar un correo a uno de tus clientes|[2,*] No se pudieron entregar :n correos a tus clientes',
        'intro' => '{1} Esta dirección no pudo recibir nuestro correo. Ahora está bloqueada: no se le envían más correos hasta que se corrija.|[2,*] Estas :n direcciones no pudieron recibir nuestro correo. Ahora están bloqueadas: no se les envían más correos hasta que se corrijan.',
        'after' => 'Cambiar la dirección en la ficha, o pulsar Desbloquear, quita el bloqueo y cierra la tarea roja.',
        'button' => 'Abrir mis tareas',
    ],
];
