# Los Cimientos del Reino — Grimorio de la Hermandad

Plataforma de fichas para la campaña de rol de Warcraft *Los Cimientos del Reino*, sistema Épsilon. Funciona como plugin de WordPress en **cimientosdelreino.cl**.

- Ingreso con Discord, solo por invitación de las DM.
- Fichas de jugadores, PNJ y enemigos.
- Campañas paralelas con su propio link de ingreso.
- Compendio editable: manual, razas, clases, grimorios y estados.
- Biblioteca compartida y notas privadas.

## Estructura

| Ruta | Qué es |
|---|---|
| `cimientos-del-reino.php` | Plugin de WordPress: roles, API, ingreso con Discord, campañas, seguridad. |
| `src/app.html` | La aplicación completa: estilos, estructura y código. |
| `src/seed.js` | Contenido base del compendio: reglas, clases, habilidades, manual. |
| `img/` | Logo de la campaña. |
| `build.py` | Arma el plugin instalable. |

## Armar el plugin

Requiere Python 3:

```
python3 build.py
```

Crea `dist/cimientos-del-reino.zip`. En WordPress se instala en **Plugins → Añadir nuevo → Subir plugin → Reemplazar el actual por el subido**.

## Importante

- **Lo que no está aquí:** el Client Secret de Discord, las cuentas y los datos de las fichas viven en la base de datos del sitio. Nunca subas contraseñas ni claves a este repositorio.
- **Respaldo de la base de datos:** las fichas y el compendio editado se respaldan con un plugin como UpdraftPlus. Este repositorio guarda solo el código.
- **Repositorio privado:** el contenido del compendio es material propio de la campaña. Mantén el repositorio en **privado**.
