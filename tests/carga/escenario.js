// Prueba de carga (cargabilidad) del sistema web con k6 — indicador de logro 2 (IL 3.2).
//
// Simula personas de caja que ingresan al sistema y recorren las pantallas de uso diario.
// Solo hace lecturas (GET): no registra ventas ni modifica el inventario del ambiente.
// Se ejecuta contra el ambiente de pruebas (web-pruebas), nunca contra producción.
//
// Variables: BASE_URL, EMAIL, PASSWORD, VUS_MAX (usuarios simultáneos), DURACION (meseta).
import http from 'k6/http';
import { check, group, sleep } from 'k6';

const BASE = __ENV.BASE_URL;
const VUS_MAX = parseInt(__ENV.VUS_MAX || '20', 10);
const DURACION = __ENV.DURACION || '3m';

export const options = {
    scenarios: {
        caja: {
            executor: 'ramping-vus',
            startVUs: 0,
            stages: [
                { duration: '30s', target: VUS_MAX },  // subida gradual
                { duration: DURACION, target: VUS_MAX }, // meseta
                { duration: '30s', target: 0 },        // bajada
            ],
        },
    },
    // Criterios de aceptación de la prueba
    thresholds: {
        http_req_failed: ['rate<0.01'],           // menos de 1 % de errores
        http_req_duration: ['p(95)<1500'],        // 95 % de las respuestas bajo 1,5 s
        'http_req_duration{pantalla:venta}': ['p(95)<1500'],
        checks: ['rate>0.99'],
    },
};

function token(html) {
    const m = html.match(/name="_token"\s+value="([^"]+)"/);
    return m ? m[1] : '';
}

export default function () {
    // Ingreso una vez por usuario virtual; la cookie de sesión se mantiene entre iteraciones
    if (__ITER === 0) {
        group('ingreso', () => {
            const login = http.get(`${BASE}/login`, { tags: { pantalla: 'login' } });
            const res = http.post(`${BASE}/login`, {
                _token: token(login.body),
                email: __ENV.EMAIL,
                password: __ENV.PASSWORD,
            }, { tags: { pantalla: 'login' } });
            check(res, { 'ingreso correcto': (r) => r.status === 200 && r.url.indexOf('/login') === -1 });
        });
    }

    const pantallas = [
        ['panel', '/'],
        ['venta', '/ventas/crear'],
        ['productos', '/productos'],
        ['ventas', '/ventas'],
    ];
    for (const [nombre, ruta] of pantallas) {
        const r = http.get(`${BASE}${ruta}`, { tags: { pantalla: nombre } });
        check(r, { [`${nombre} responde 200`]: (x) => x.status === 200 });
        sleep(1 + Math.random() * 2); // tiempo de lectura de la persona
    }
}

export function handleSummary(data) {
    const m = data.metrics;
    const ms = (v) => (v === undefined ? '-' : `${Math.round(v)} ms`);
    const filas = Object.keys(m)
        .filter((k) => k.startsWith('http_req_duration{pantalla:'))
        .map((k) => `| ${k.slice(27, -1)} | ${ms(m[k].values['p(95)'])} | ${ms(m[k].values.avg)} |`);
    const umbrales = Object.entries(m)
        .filter(([, v]) => v.thresholds)
        .map(([k, v]) => `| \`${k}\` | ${Object.entries(v.thresholds).map(([t, r]) => `${t}: ${r.ok ? 'OK' : 'NO CUMPLE'}`).join('; ')} |`);
    const md = [
        '# Resultado de la prueba de carga',
        '',
        `- Ambiente: ${BASE}`,
        `- Usuarios simultáneos (máximo): ${VUS_MAX}; meseta: ${DURACION}`,
        `- Solicitudes: ${m.http_reqs.values.count} (${m.http_reqs.values.rate.toFixed(1)} por segundo)`,
        `- Errores HTTP: ${(m.http_req_failed.values.rate * 100).toFixed(2)} %`,
        `- Tiempo de respuesta: promedio ${ms(m.http_req_duration.values.avg)}, p95 ${ms(m.http_req_duration.values['p(95)'])}, máximo ${ms(m.http_req_duration.values.max)}`,
        `- Verificaciones correctas: ${(m.checks.values.rate * 100).toFixed(2)} %`,
        '',
        '| Pantalla | p95 | Promedio |',
        '|---|---|---|',
        ...filas,
        '',
        '| Métrica | Umbral |',
        '|---|---|',
        ...umbrales,
        '',
    ].join('\n');
    return { 'resultado-carga.md': md, 'resultado-carga.json': JSON.stringify(data, null, 2), stdout: md };
}
