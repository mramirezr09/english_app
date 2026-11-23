#!/usr/bin/env bash
#
# Certificado autofirmado HTTPS + vhost Apache para la practica oral (microfono).
#
# El navegador solo habilita getUserMedia en contexto seguro (localhost o
# HTTPS). Este script, ejecutado en el servidor Ubuntu con sudo:
#   1. Genera un certificado autofirmado con SAN (todas las IPs de la maquina
#      + un hostname) y validez <= 397 dias (politica actual de Chrome/Edge
#      para certificados importados a mano).
#   2. Habilita los modulos de Apache necesarios.
#   3. Escribe/activa el vhost HTTPS (PHP-FPM si esta disponible; si no,
#      proxy inverso al php -S del README) con rollback si configtest falla.
#   4. Imprime como confiar el .crt en Windows/Android/iOS.
#
# En Windows (desarrollo) NO hace falta nada: usar http://localhost:8082.
#
# Uso:
#   sudo bash bin/make-self-signed.sh            # interactivo
#   sudo bash bin/make-self-signed.sh --yes      # sin preguntas
#   sudo bash bin/make-self-signed.sh --ip 192.168.1.50 --hostname english.local
#   sudo bash bin/make-self-signed.sh --force    # regenerar aunque este vigente
#   sudo bash bin/make-self-signed.sh --no-vhost # solo el certificado
#
set -euo pipefail

SSL_DIR=/etc/apache2/ssl
KEY="$SSL_DIR/english_app.key"
CRT="$SSL_DIR/english_app.crt"
SITE_NAME=english-ssl
SITE_CONF="/etc/apache2/sites-available/$SITE_NAME.conf"
BACKUP_NAME="$SITE_CONF.bak"
PHP_SERVER_PORT=8082

if [[ -t 1 ]]; then
    GREEN=$'\e[32m'; YELLOW=$'\e[33m'; RED=$'\e[31m'; BOLD=$'\e[1m'; OFF=$'\e[0m'
else
    GREEN=''; YELLOW=''; RED=''; BOLD=''; OFF=''
fi
step() { printf '%s==>%s %s\n' "$GREEN" "$OFF" "$1"; }
warn() { printf '%saviso:%s %s\n' "$YELLOW" "$OFF" "$1"; }
die()  { printf '%serror:%s %s\n' "$RED" "$OFF" "$1" >&2; exit 1; }

usage() {
    sed -n '3,23p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
    exit 0
}

# ---------------------------------------------------------------- flags --
DOMAIN="english.local"
DAYS=397
FORCE=0
ASSUME_YES=0
INSTALL_VHOST="ask"
EXTRA_IPS=()

while [[ $# -gt 0 ]]; do
    case "$1" in
        --ip)        [[ $# -ge 2 ]] || die "--ip necesita un valor"; EXTRA_IPS+=("$2"); shift 2 ;;
        --hostname)  [[ $# -ge 2 ]] || die "--hostname necesita un valor"; DOMAIN="$2"; shift 2 ;;
        --days)      [[ $# -ge 2 ]] || die "--days necesita un valor"; DAYS="$2"; shift 2 ;;
        --force)     FORCE=1; shift ;;
        --yes|-y)    ASSUME_YES=1; INSTALL_VHOST="yes"; shift ;;
        --no-vhost)  INSTALL_VHOST="no"; shift ;;
        --help|-h)   usage ;;
        *)           die "Opcion desconocida: $1 (usa --help)" ;;
    esac
done

[[ $EUID -eq 0 ]] || die "Ejecutalo con sudo: sudo bash bin/make-self-signed.sh"
[[ "$(uname -s)" == "Linux" ]] || die "Este script es para el servidor Ubuntu. En Windows usa http://localhost:8082 (localhost ya es contexto seguro)."
command -v openssl >/dev/null 2>&1 || die "Falta openssl (sudo apt install openssl)."

if [[ $DAYS -gt 397 ]]; then
    warn "Chrome/Edge rechazan certificados importados a mano de mas de 398 dias. Uso 397."
    DAYS=397
fi

# --------------------------------------------------------------- hosts --
mapfile -t DETECTED_IPS < <(hostname -I 2>/dev/null | tr ' ' '\n' | grep -E '^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$' || true)
IPS=("${DETECTED_IPS[@]}" "${EXTRA_IPS[@]:-}")
# dedup conservando el orden
mapfile -t IPS < <(printf '%s\n' "${IPS[@]}" | awk 'NF && !seen[$0]++')

if [[ ${#IPS[@]} -eq 0 ]]; then
    if [[ $ASSUME_YES -eq 1 ]]; then
        die "No detecte ninguna IP. Pasala con --ip."
    fi
    read -r -p "No detecte IPs de red. IP del servidor: " ONE || true
    [[ -n "$ONE" ]] && IPS+=("$ONE")
fi

step "Certificado para: hostname $DOMAIN, IPs: ${IPS[*]}"

# ------------------------------------------------- idempotencia/renovacion --
NEED_GEN=1
if [[ -f $CRT && -f $KEY ]]; then
    if openssl x509 -checkend $((30 * 86400)) -noout -in "$CRT" >/dev/null 2>&1; then
        SAN_NOW=$(openssl x509 -noout -ext subjectAltName -in "$CRT" 2>/dev/null || true)
        COVERED=1
        for ip in "${IPS[@]}"; do
            [[ "$SAN_NOW" == *"$ip"* ]] || COVERED=0
        done
        [[ "$SAN_NOW" == *"$DOMAIN"* ]] || COVERED=0
        if [[ $COVERED -eq 1 && $FORCE -eq 0 ]]; then
            NEED_GEN=0
            step "Ya existe un certificado vigente que cubre estas IPs/hostname (usa --force para regenerar)."
        elif [[ $COVERED -eq 0 && $FORCE -eq 0 && $ASSUME_YES -eq 0 ]]; then
            read -r -p "El certificado actual no cubre alguna IP/hostname. Regenerar? [S/n] " REPLY || REPLY=S
            [[ "${REPLY:-S}" =~ ^[Nn] ]] && NEED_GEN=0 || NEED_GEN=1
        fi
    else
        warn "El certificado existente vence en menos de 30 dias: lo regenero."
    fi
fi

# ------------------------------------------------------------- generar --
if [[ $NEED_GEN -eq 1 ]]; then
    mkdir -p "$SSL_DIR"
    STAMP=$(date +%Y%m%d-%H%M)
    [[ -f $KEY ]] && cp "$KEY" "$KEY.bak-$STAMP" && chmod 600 "$KEY.bak-$STAMP"
    [[ -f $CRT ]] && cp "$CRT" "$CRT.bak-$STAMP"

    SAN="DNS:localhost,DNS:$DOMAIN"
    for ip in "${IPS[@]}"; do SAN+=",IP:$ip"; done

    step "Generando clave + certificado ($DAYS dias, SAN: $SAN)"
    openssl req -x509 -nodes -newkey rsa:2048 \
        -days "$DAYS" \
        -keyout "$KEY" -out "$CRT" \
        -subj "/CN=$DOMAIN" \
        -addext "subjectAltName=$SAN" \
        -addext "extendedKeyUsage=serverAuth" 2>/dev/null

    chmod 600 "$KEY"
    chmod 644 "$CRT"
    step "Listo: $CRT (publico) y $KEY (privada, nunca sale del servidor)."
fi

# ---------------------------------------------------------- apache mod --
HAS_APACHE=0
command -v apache2ctl >/dev/null 2>&1 && command -v a2enmod >/dev/null 2>&1 && HAS_APACHE=1

FPM_SOCKET=""
for sock in /run/php/php*-fpm.sock; do
    [[ -e $sock ]] && FPM_SOCKET=$sock && break
done
FPM_VERSION=""
[[ -n $FPM_SOCKET ]] && FPM_VERSION=$(basename "$FPM_SOCKET" | sed -E 's/php(.*)-fpm\.sock/\1/')

if [[ $INSTALL_VHOST == "ask" ]]; then
    if [[ $HAS_APACHE -eq 1 ]]; then
        if [[ -t 0 ]]; then
            read -r -p "Instalar/actualizar el vhost HTTPS de Apache? [S/n] " REPLY
            [[ "${REPLY:-S}" =~ ^[Nn] ]] && INSTALL_VHOST="no" || INSTALL_VHOST="yes"
        else
            INSTALL_VHOST="yes"
        fi
    else
        INSTALL_VHOST="no"
    fi
fi

DOCROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/public"

write_vhost() {
    local tmp
    tmp=$(mktemp)
    {
        echo "# Generado por bin/make-self-signed.sh el $(date '+%Y-%m-%d %H:%M')."
        echo "# Regenerar: sudo bash bin/make-self-signed.sh --force"
        echo ""
        echo "<VirtualHost *:80>"
        echo "    ServerName $DOMAIN"
        echo "    Redirect permanent / https://$DOMAIN/"
        echo "</VirtualHost>"
        echo ""
        echo "<VirtualHost *:443>"
        echo "    ServerName $DOMAIN"
        echo "    DocumentRoot $DOCROOT"
        echo ""
        echo "    SSLEngine on"
        echo "    SSLCertificateFile    $CRT"
        echo "    SSLCertificateKeyFile $KEY"
        echo ""
        echo "    <Directory $DOCROOT>"
        echo "        AllowOverride All"
        echo "        Require all granted"
        echo "    </Directory>"
        echo ""
        if [[ -n $FPM_SOCKET ]]; then
            echo "    # PHP-FPM ($FPM_SOCKET)"
            echo "    <FilesMatch \\.php\$>"
            echo "        SetHandler \"proxy:unix:$FPM_SOCKET|fcgi://127.0.0.1\""
            echo "    </FilesMatch>"
        else
            echo "    # Proxy inverso al php -S en 127.0.0.1:$PHP_SERVER_PORT (levantalo con start_server.sh"
            echo "    # o el servicio english_app). Mejor aun: instalar php-fpm y re-correr este script."
            echo "    ProxyPreserveHost On"
            echo "    ProxyPass        / http://127.0.0.1:$PHP_SERVER_PORT/ retry=1"
            echo "    ProxyPassReverse / http://127.0.0.1:$PHP_SERVER_PORT/"
        fi
        echo ""
        echo "    # Microfono habilitado para esta pagina (practica oral)."
        echo "    Header always set Permissions-Policy \"microphone=(self)\""
        echo ""
        echo "    ErrorLog \${APACHE_LOG_DIR}/english_ssl_error.log"
        echo "    CustomLog \${APACHE_LOG_DIR}/english_ssl_access.log combined"
        echo "</VirtualHost>"
    } > "$tmp"
    cat "$tmp"
    rm -f "$tmp"
}

if [[ $INSTALL_VHOST == "yes" ]]; then
    [[ $HAS_APACHE -eq 1 ]] || die "Apache no esta instalado (apache2ctl no encontrado). Usa --no-vhost o instala apache2."

    step "Habilitando modulos (ssl rewrite headers proxy proxy_http proxy_fcgi)"
    a2enmod --quiet ssl rewrite headers proxy proxy_http proxy_fcgi >/dev/null 2>&1 || \
        a2enmod ssl rewrite headers proxy proxy_http proxy_fcgi || true

    if [[ -n $FPM_VERSION ]] && command -v a2enconf >/dev/null 2>&1; then
        a2enconf "php$FPM_VERSION-fpm" >/dev/null 2>&1 || true
        step "Usando PHP-FPM $FPM_VERSION"
    else
        warn "No encontre PHP-FPM. El vhost apuntara como proxy a 127.0.0.1:$PHP_SERVER_PORT (php -S)."
        warn "Para multi-proceso instala: sudo apt install php-fpm && re-corre este script."
    fi

    if [[ -f $SITE_CONF ]]; then
        cp "$SITE_CONF" "$BACKUP_NAME-$(date +%Y%m%d-%H%M)"
        step "Vhost previo respaldado en $SITE_CONF.bak-*"
    fi

    step "Escribiendo $SITE_CONF (docroot: $DOCROOT)"
    write_vhost > "$SITE_CONF"
    chmod 644 "$SITE_CONF"

    # www-data tiene que poder recorrer la ruta hasta public/. En /home suele
    # faltar el permiso de ejecucion en el directorio del usuario.
    if [[ $DOCROOT == /home/* ]]; then
        HOME_DIR="/home/$(echo "$DOCROOT" | cut -d/ -f3)"
        warn "El docroot esta bajo $HOME_DIR. Si el navegador muestra 403/500, falta permiso de recorrido:"
        echo "      sudo namei -l $DOCROOT        # muestra que tramo niega el acceso"
        echo "      sudo chmod o+x $HOME_DIR      # y asi con cada tramo que reporte namei"
        echo "   (la alternativa recomendada es mover el proyecto a /var/www/english_app)"
    fi

    a2ensite "$SITE_NAME" >/dev/null 2>&1 || true

    if ! apache2ctl configtest >/dev/null 2>&1; then
        warn "configtest fallo; reviro el vhost anterior."
        LAST_BACKUP=$(ls -1 "$SITE_CONF".bak-* 2>/dev/null | tail -1 || true)
        if [[ -n $LAST_BACKUP ]]; then
            cp "$LAST_BACKUP" "$SITE_CONF"
        else
            rm -f "$SITE_CONF"
            a2dissite "$SITE_NAME" >/dev/null 2>&1 || true
        fi
        apache2ctl configtest || true
        die "Revisa 'apache2ctl configtest' y volve a intentar."
    fi

    if command -v systemctl >/dev/null 2>&1; then
        systemctl reload apache2
    else
        service apache2 reload
    fi
    step "Apache recargado con HTTPS."

    if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q "Status: active"; then
        ufw allow 443/tcp >/dev/null && step "Puerto 443 abierto en ufw."
    fi
elif [[ $INSTALL_VHOST == "no" && $HAS_APACHE -eq 1 ]]; then
    step "Vhost NO instalado (--no-vhost). Contenido sugerido para $SITE_CONF:"
    echo "----------------------------------------------------------------"
    write_vhost
    echo "----------------------------------------------------------------"
fi

# ------------------------------------------------------------ resumen --
echo
echo "${BOLD}Certificado:${OFF}"
openssl x509 -noout -enddate -subject -in "$CRT" 2>/dev/null || true
echo
if [[ $INSTALL_VHOST == "yes" ]]; then
    CODE=$(curl -ks -o /dev/null -w '%{http_code}' -H "Host: $DOMAIN" https://localhost/ || echo 000)
    echo "${BOLD}Prueba local: HTTP $CODE${OFF} (200 o 302 = OK). Desde otro dispositivo: https://${IPS[0]:-$DOMAIN}/"
    echo
fi
cat <<EOF
${BOLD}Confiar el certificado en cada dispositivo (opcional; sin esto alcanza
con aceptar la advertencia del navegador una vez):${OFF}

  Copiar el .crt (solo el publico, NUNCA la .key):
    scp ${SUDO_USER:-usuario}@${IPS[0]:-servidor}:$CRT .

  Windows: doble clic sobre english_app.crt > Instalar certificado >
           Equipo local > "Entidades de certification raiz de confianza".
  Android: Ajustes > Seguridad > Instalar un certificado de CA.
  iOS:     Airdrop/mail del .crt > Ajustes > Perfil descargado > Instalar,
           y luego Ajustes > General > Info > "Ajustes de confianza de
           certificados" > activar confianza total.

El certificado vence el $(date -d "$(openssl x509 -noout -enddate -in "$CRT" | cut -d= -f2)" '+%Y-%m-%d' 2>/dev/null || echo "en $DAYS dias").
Para renovar: sudo bash bin/make-self-signed.sh --force  (y reimportar el .crt).
EOF
