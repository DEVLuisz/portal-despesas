<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />

<title>{{ isset($title) ? $title.' · Ravanet' : 'Ravanet · Portal de Despesas e Compras' }}</title>

<link rel="icon" type="image/png" sizes="180x180" href="/img/icone-180.png" />
<link rel="apple-touch-icon" href="/img/icone-180.png" />
<meta name="theme-color" content="#B40404" />

@vite(['resources/css/app.css', 'resources/js/app.js'])
@fluxAppearance
