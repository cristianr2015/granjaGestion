# Campo · Gestión de granja

Aplicación web en español para registrar animales, forraje y ventas. Node.js sirve la interfaz HTML5 y recibe las peticiones del navegador. PHP procesa los registros y MySQL 8.4 guarda los datos y las fotos.

## Iniciar en Windows

Con Docker Desktop abierto y configurado para contenedores Linux, abrí PowerShell en la carpeta del proyecto. Si ya tenés un archivo `.env` configurado, pasá directamente a `docker compose up`. Si necesitás crearlo, ejecutá estos comandos.

```powershell
Copy-Item .env.example .env
notepad .env
```

Elegí claves propias para `MYSQL_PASSWORD` y `MYSQL_ROOT_PASSWORD`. Podés cambiar el puerto `APP_PORT`. Si una clave contiene `$` o `#`, encerrala entre comillas simples en el archivo `.env`.

Si vas a usar un servidor SMTP con contraseña o un bot de Telegram, generá `APP_KEY` una sola vez y conservá esa clave junto con el respaldo de la base. La instalación de esta carpeta ya la incluye en `.env`. Para generar el valor en otra instalación, ejecutá lo siguiente si el archivo aún no tiene `APP_KEY`.

```powershell
$appKey = [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
Add-Content .env "APP_KEY=$appKey"
```

```powershell
docker compose up --build -d
docker compose ps
```

Para una base nueva, definí `ADMIN_PASSWORD` en `.env` antes del primer arranque. Usá una clave de 12 a 72 bytes o configurá un hash de PHP en `ADMIN_PASSWORD_HASH`. El contenedor de PHP ejecuta `api/seeds.php` antes de iniciar Apache y crea el administrador si todavía no existe. Abrí [Campo en el navegador](http://localhost:3000) e ingresá con la cuenta configurada. Desde **Usuarios** podés dar acceso a otras personas.

Usá `docker compose down` para detener los servicios. El volumen de MySQL conserva los registros y las fotos entre reinicios. El servicio web escucha únicamente en la computadora donde se ejecuta.

## Registrar la actividad

- **Animales.** Cargá una compra con fecha, especie, cantidad y medio de pago. Si compraste por unidad, ingresá el precio de un animal. Si compraste por lote, ingresá el precio total. Si pagaron directamente uno o más socios, elegí **Aporte de socios** e ingresá cuánto puso cada uno. La suma debe cubrir el total de la compra. Campo registra un aporte a nombre de cada socio y reconoce la compra completa como gasto del mes.
- **Alimentos.** Cargá cada balanceado o forraje con su stock mínimo en kg. Comprá por kilo o por bolsa de 25 kg. Podés pagar desde Caja o usar **Aporte de socios** e ingresar cuánto pagó cada uno. El stock se lleva en kilos. Si cargás existencias que ya tenías, podés dejar el medio de pago del stock inicial vacío.
- **Consumos.** Desde el lote, seleccioná un forraje y registrá los kg utilizados. Si querés llevar la inversión individual, asigná a cada animal un número fijo del 1 a la cantidad adquirida y usalo al cargar consumos. Los registros sin número corresponden al lote completo. El promedio de la tarjeta divide todo el consumo del lote por la cantidad original comprada.
- **Tablero.** Compará las compras de animales y alimentos y los gastos generales con los cobros de ventas y rifas. La diferencia mensual resta los gastos totales a los cobros del mes. Los ingresos se agrupan por fecha de cobro en Caja. El consumo se valora al costo promedio ponderado. La alerta se activa cuando el stock alcanza el mínimo o queda por debajo.

La moneda es el peso argentino y las fechas del tablero usan la zona horaria de Buenos Aires.

## Usuarios y actividad

Cada persona debe ingresar con su propia cuenta. En **Usuarios**, los administradores pueden crear cuentas, editar el nombre y rol, restablecer contraseñas y eliminar accesos. Eliminar una cuenta conserva su historial. El administrador actual conserva su rol y su acceso. Cada persona puede cambiar su contraseña desde el menú de su cuenta.

**Actividad** muestra quién registró cada operación y cuándo. El administrador puede filtrar por usuario. Los operadores ven su propia actividad. Caja identifica quién registró cada movimiento y las tarjetas de ventas identifican quién registró la reserva, la entrega y el cobro. Los movimientos anteriores a esta función quedan con el usuario sin registrar cuando no hay datos para atribuirlos.

## Reservas, entregas y caja

1. En **Reservas y ventas → Nueva reserva**, ingresá el cliente, el vendedor, la especie, la fecha de entrega acordada y el precio por kilo. Si ya estimaste el peso faenado, cargalo para ver el total estimado antes de guardar. Podés cambiar el vendedor desde la tarjeta. Cada reserva corresponde a un animal. Si asociás el lote, Campo aparta el animal del stock disponible. Cancelar la reserva devuelve esa unidad al lote.
2. En **Registrar entrega**, cargá la fecha real y el peso faenado. Elegí **Efectivo** o **Mercado Pago** si ya te abonaron. Campo calcula el total, lo acredita en la cuenta elegida y marca la venta como cobrada.
3. Si elegiste **Pendiente de cobro**, usá **Registrar cobro** cuando recibas la plata y elegí la fecha y la cuenta de destino.
4. En **Caja → Registrar gasto**, cargá la fecha, el monto, el motivo y quién hizo el gasto. Campo identifica también al usuario que lo registra. Si elegís Efectivo o Mercado Pago, descuenta el importe de esa cuenta. Si los socios pagaron directamente, elegí **Aporte de socios** y repartí el importe. El historial de **Gastos generales** muestra todos los medios de pago.

En cada tarjeta podés **Editar**, **Duplicar** o **Eliminar**. La copia es una reserva pendiente con los datos precargados y su propio cobro. Si editás el importe de una venta cobrada, Caja registra la diferencia. Eliminar conserva la operación en el historial de actividad, libera el lote si correspondía y revierte el cobro registrado.

Para empezar con saldos reales, el administrador puede cargarlos en **Caja → Saldos iniciales**. Usá el saldo anterior a los movimientos que vayas a registrar en Campo. Las operaciones anteriores a Caja se conservan como historial. Sus cuentas de pago se desconocen y por eso no generan movimientos retroactivos. El saldo de Mercado Pago se calcula a partir de lo registrado en Campo.

## Configuración, aportes y correo

- **Apariencia.** Cada usuario puede guardar el modo claro u oscuro en **Configuración**.
- **Socios.** El administrador puede crear, editar y desactivar socios. Los aportes previos de socios inactivos siguen disponibles en el historial.
- **Especies de animales.** El catálogo empieza con especies habituales e incorpora las ya registradas en tus lotes. Desde **Configuración**, el administrador puede agregar, renombrar, desactivar o eliminar especies del catálogo. Los lotes previos conservan su especie y siguen siendo editables. Si volvés a agregar una especie eliminada, queda disponible para nuevas compras.
- **Aportes.** En **Aportes → Registrar aporte**, seleccioná un socio activo e ingresá la fecha, el monto y el motivo. Elegí un mes en **Informe mensual** para consultar el total, revisar sus movimientos o descargarlos en CSV con importes en pesos.
- **SMTP.** Desde **Configuración**, el administrador define el servidor, el puerto, el tipo de conexión, el remitente, las credenciales y hasta cinco destinatarios. Para una cuenta autenticada, elegí STARTTLS o TLS implícito según tu proveedor. Guardá los datos y usá **Enviar correo de prueba**. Los destinatarios reciben los avisos en copia oculta.
- **Alertas.** Si están activadas, se envía un correo cuando un consumo hace que el stock llegue al mínimo o quede por debajo. La compra o el consumo permanece registrado si el servidor de correo falla.

Al reconstruir con `docker compose up --build -d`, el arranque de PHP agrega las tablas nuevas a la base y conserva los datos del volumen existente.

## Telegram

1. Creá un bot con [BotFather](https://t.me/BotFather) y copiá su token. [Guía oficial para crear un bot](https://core.telegram.org/bots/tutorial).
2. Abrí el chat privado con el bot y enviá `/start`. Para usar un grupo, agregá el bot y enviá `/start@nombre_de_tu_bot` en ese grupo.
3. En **Configuración → Telegram**, pegá el token y usá **Buscar chats recientes**. Elegí el chat o ingresá su ID numérico si ya lo conocés. Si el bot usa un webhook, ingresá el ID manualmente.
4. Guardá la configuración y pulsá **Enviar mensaje de prueba**. Activá **Enviar alertas de stock bajo por Telegram** si querés que ese chat reciba una alerta cuando un consumo alcance o cruce el mínimo.

Telegram y el correo tienen controles independientes. El token de Telegram se guarda cifrado y el navegador no recupera su valor después de guardar.

## Rifas y sorteos

En **Rifas y sorteos → Nueva rifa**, cargá el nombre, la fecha del sorteo y el precio por número. Abrí su tarjeta para ver los números del **00 al 99**. Al elegir un número libre, ingresá el nombre y apellido del comprador y seleccioná quién lo vendió. Podés dejarlo pendiente de pago o registrar el cobro en Efectivo o Mercado Pago. Abrí un número pendiente para actualizar sus datos o cobrarlo. Cada cobro ingresa una sola vez en la cuenta elegida de Caja.
