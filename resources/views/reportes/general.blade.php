@extends('layouts.admin')

@section('title', tenant_title('Reporte general y por persona'))
@section('page-title', 'Reporte general y por persona')

@section('content')
@php
    $numero = fn (float $monto) => \App\Services\Reportes\Dinero::formato($monto);
    $cantidad = $lote->cantidad();
    $enCurso = $lote->periodo->mesEnCurso();
@endphp
<div class="space-y-6">

    {{-- 1. Corte --}}
    <form method="GET" action="{{ route('reportes.general') }}" class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 sm:p-6">
        <h2 class="text-lg font-semibold text-gray-900">1. Elija el corte</h2>
        <div class="flex flex-wrap items-center gap-4 mt-3">
            <div>
                <label for="corte" class="sr-only">Corte</label>
                <select name="corte" id="corte" onchange="this.form.submit()"
                        class="min-h-[44px] w-full rounded-lg border-gray-300 text-lg font-semibold shadow-sm focus:border-blue-500 focus:ring-blue-500">
                    @foreach($cortes as $opcion)
                        <option value="{{ $opcion->clave() }}" @selected($opcion->clave() === $elegido->clave())>{{ $opcion->nombre() }}{{ $opcion->terminado() ? '' : ' (en curso)' }}</option>
                    @endforeach
                </select>
            </div>
            <label class="inline-flex items-center gap-2 min-h-[44px] text-sm text-gray-700">
                <input type="checkbox" name="inactivas" value="1" onchange="this.form.submit()" @checked($inactivas)
                       class="w-5 h-5 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                Incluir también a las personas inactivas
            </label>
            <noscript><button type="submit" class="btn-primary">Ver</button></noscript>
        </div>
        <p class="text-sm text-gray-600 mt-3">
            {{ $lote->periodo->textoFechas() }}: <strong>{{ $cantidad }} {{ $cantidad === 1 ? 'persona' : 'personas' }}</strong> con aportes o promesas.
        </p>
        @if($enCurso)
            <p class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 mt-3">
                {{ $enCurso->nombre }} todavía no termina, así que lo prometido de ese mes no se cuenta aún.
                @if($anterior)
                    Este corte acaba de empezar: para el que ya cerró, elija <strong>{{ $anterior->nombre() }}</strong> aquí arriba.
                @elseif($enCurso->clave === $elegido->hasta->format('Y-m'))
                    Para el informe final de este corte, vuelva en {{ $siguienteMes }} y elija <strong>{{ $elegido->nombre() }}</strong> aquí arriba.
                @endif
            </p>
        @endif
        @if($inactivasFuera > 0)
            <p class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 mt-3">
                {{ $inactivasFuera === 1 ? 'Hay 1 persona inactiva que dio en estas fechas y no está incluida.' : "Hay {$inactivasFuera} personas inactivas que dieron en estas fechas y no están incluidas." }}
                Marque la casilla si las quiere en el reporte.
            </p>
        @endif
    </form>

    @if($cantidad === 0)
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 px-6 py-12 text-center">
            <p class="text-gray-700 font-medium">No hay aportes ni promesas en este corte ({{ $elegido->nombre() }}).</p>
        </div>
    @else
    {{-- 2. De todos --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 sm:p-6">
        <h2 class="text-lg font-semibold text-gray-900">2. Descargue el de todos</h2>
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mt-4">
            <div class="flex flex-col rounded-lg border-2 border-green-200 bg-green-50 p-4">
                <h3 class="font-semibold text-gray-900">Excel completo</h3>
                <p class="text-sm text-gray-700 mt-1 mb-4">Una hoja «General» con todos y después una hoja por cada persona.</p>
                <a href="{{ route('reportes.general.excel', $parametros) }}" class="btn-success w-full justify-center mt-auto">Descargar Excel</a>
            </div>
            <div class="flex flex-col rounded-lg border border-gray-200 p-4">
                <h3 class="font-semibold text-gray-900">PDF general</h3>
                <p class="text-sm text-gray-700 mt-1 mb-4">El total de la iglesia y una línea por persona. Corto, para leer o imprimir.</p>
                <div class="flex gap-2 mt-auto">
                    <a href="{{ route('reportes.general.pdf', $parametros + ['accion' => 'ver']) }}" target="_blank" rel="noopener" class="btn-secondary flex-1 justify-center">Ver</a>
                    <a href="{{ route('reportes.general.pdf', $parametros) }}" class="btn-primary flex-1 justify-center">Descargar</a>
                </div>
            </div>
            <div class="flex flex-col rounded-lg border border-gray-200 p-4">
                <h3 class="font-semibold text-gray-900">PDF por persona, todos juntos</h3>
                <p class="text-sm text-gray-700 mt-1 mb-4">Una hoja para cada persona, lista para imprimir y entregar.</p>
                <div class="flex gap-2 mt-auto">
                    <a href="{{ route('reportes.general.pdf-personas', $parametros + ['accion' => 'ver']) }}" target="_blank" rel="noopener" class="btn-secondary flex-1 justify-center">Ver</a>
                    <a href="{{ route('reportes.general.pdf-personas', $parametros) }}" class="btn-primary flex-1 justify-center">Descargar</a>
                </div>
            </div>
        </div>
    </div>

    {{-- 3. De una persona --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden"
         x-data="{ buscar: '', limpio(t) { return t.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '') } }">
        <div class="p-4 sm:p-6 border-b border-gray-200">
            <h2 class="text-lg font-semibold text-gray-900">3. O descargue el de una sola persona</h2>
            <label for="buscar" class="sr-only">Buscar por nombre</label>
            <input type="search" id="buscar" x-model="buscar" placeholder="Escriba el nombre…" autocomplete="off"
                   class="mt-3 w-full sm:max-w-md min-h-[44px] rounded-lg border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
        </div>
        <div class="table-scroll">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50">
                    <tr>
                        <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Nombre</th>
                        <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Total que dio</th>
                        <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Sus promesas</th>
                        <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Descargar</th>
                    </tr>
                </thead>
                <tbody class="bg-white divide-y divide-gray-100">
                    @foreach($lote->estados as $datos)
                    @php $deLaPersona = ['persona' => $datos['persona']->id, 'corte' => $elegido->clave()]; @endphp
                    <tr class="hover:bg-gray-50" x-show="buscar === '' || limpio(@js($datos['persona']->nombre)).includes(limpio(buscar.trim()))">
                        <td class="px-4 py-2 font-medium text-gray-900">{{ $datos['persona']->nombre }}</td>
                        <td class="px-4 py-2 text-right whitespace-nowrap">{{ $numero($datos['total_dado']) }}</td>
                        <td class="px-4 py-2 whitespace-nowrap">
                            @if(! $datos['tiene_compromisos'])
                                <span class="text-gray-500">Sin promesa</span>
                            @elseif($datos['al_dia'])
                                <span class="font-semibold text-green-700">Al día</span>
                            @else
                                <span class="text-red-700">Le falta {{ $numero(abs($datos['diferencia'])) }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-right whitespace-nowrap">
                            <a href="{{ route('reportes.general.persona', $deLaPersona + ['formato' => 'pdf']) }}" class="btn-secondary" aria-label="PDF de {{ $datos['persona']->nombre }}">PDF</a>
                            <a href="{{ route('reportes.general.persona', $deLaPersona + ['formato' => 'excel']) }}" class="btn-secondary" aria-label="Excel de {{ $datos['persona']->nombre }}">Excel</a>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
                <tfoot class="bg-gray-100 font-semibold" x-show="buscar === ''">
                    <tr>
                        <td class="px-4 py-3">Total ({{ $cantidad }} {{ $cantidad === 1 ? 'persona' : 'personas' }})</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">{{ $numero($resumen['total_dado']) }}</td>
                        <td class="px-4 py-3" colspan="2">{{ $resumen['al_dia'] }} al día · {{ $resumen['pendientes'] }} pendientes</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
    @endif

    <p class="text-sm text-gray-600">
        Aquí se suman los sobres con nombre. Para el total que entró a la iglesia, con sobres sin nombre y dinero suelto, vea el
        <a href="{{ route('reportes.ingresos') }}" class="text-blue-700 underline">Reporte de ingresos</a>.
        ¿Necesita otras fechas o solo algunas personas? Use
        <a href="{{ route('reportes.estados-cuenta') }}" class="text-blue-700 underline">Estados de cuenta en lote</a>.
    </p>
</div>
@endsection
