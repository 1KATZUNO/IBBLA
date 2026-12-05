<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Tarjetas con QR de acceso personal
    |--------------------------------------------------------------------------
    |
    | contrasena_visible: el administrador puede ver la contrasena de las cuentas de rol miembro (pedido
    | expreso del cliente, para ayudar a quien la olvida). Se guarda una copia cifrada con la llave de la
    | app, nunca para administrador, tesorero, asistente, servidor ni super admin, y cada consulta queda en
    | la auditoria. Encendido por defecto. Con IBBLA_CONTRASENA_VISIBLE=false no se guarda ninguna copia
    | nueva, las que hay dejan de mostrarse y el boton "Ver contrasena" desaparece; queda "Restablecer
    | acceso" como unica via.
    |
    */

    'tarjetas' => [
        'contrasena_visible' => (bool) env('IBBLA_CONTRASENA_VISIBLE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reportes: preferencias de una instalacion
    |--------------------------------------------------------------------------
    |
    | cultos_pdf_clasico: con IBBLA_CULTOS_PDF_CLASICO=true, los botones "Ver PDF" y "Descargar PDF" del
    | Reporte de cultos entregan el "Resumen de ingresos" de una hoja con las firmas (la hoja que IBBSC usaba
    | en su sistema anterior) en vez del PDF de la plantilla comun, con los mismos cultos del filtro. Apagado
    | por defecto: es el gusto de una instalacion, no del producto, y va en el .env de ese sitio solamente.
    | El boton "Resumen con firmas (PDF)" y el Excel no cambian en ningun caso.
    |
    */

    'reportes' => [
        'cultos_pdf_clasico' => (bool) env('IBBLA_CULTOS_PDF_CLASICO', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Firmas del recuento: nombre de la firma que acompana a la de los tesoreros
    |--------------------------------------------------------------------------
    |
    | etiqueta_pastor: como se llama esa firma en la pantalla del culto y en el PDF del recuento. En IBBLA
    | firma el pastor; en IBBSC firma quien recibe el efectivo, y su .env pone
    | IBBLA_FIRMA_PASTOR_ETIQUETA="Responsable del efectivo". Solo cambia el texto: el dato se guarda igual.
    |
    */

    'firmas' => [
        'etiqueta_pastor' => env('IBBLA_FIRMA_PASTOR_ETIQUETA') ?: 'Pastor',
    ],

];
