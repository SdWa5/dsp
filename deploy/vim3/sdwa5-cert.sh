#!/bin/sh
# HTTPS certificate of the sdwa5-dsp editor, see docs/vim3.md#certificates.
#
#   export BW_SESSION="$(bw unlock --raw)"
#   deploy/vim3/sdwa5-cert.sh init <organization name> <crew collection name>
#   deploy/vim3/sdwa5-cert.sh renew
#   deploy/vim3/sdwa5-cert.sh install <ssh host>
#
# init   creates the SdWa5 DSP root CA (EC P-256, 10 years) and the editor's server certificate, and stores them in
#        Vaultwarden: "SdWa5 DSP CA" (owner only: root.crt, root.key, server.crt, server.key) and
#        "SdWa5 DSP editor" (crew collection: login crew with a generated password, the editor URLs, sdwa5-root.crt
#        and the install steps for crew devices).
# renew  issues a new server certificate from the root in Vaultwarden and replaces server.crt and server.key there.
#        Run it before the motd of the board counts down to 0, every 825 days (Apple's limit for TLS certificates).
# install copies server.crt and server.key from Vaultwarden to /etc/caddy on the board and reloads Caddy.
#
# Name constraints limit the root to the board's addresses and names, so a leaked root key cannot vouch for any
# other website. The root key never leaves Vaultwarden and a private temporary folder under $XDG_RUNTIME_DIR,
# which is removed on exit. The board holds only the server certificate and its key.
set -eu

MODE=${1:?mode: init, renew or install}
ROOT_DAYS=3650
SERVER_DAYS=825
CA_ITEM="SdWa5 DSP CA"
CREW_ITEM="SdWa5 DSP editor"

: "${BW_SESSION:?run: export BW_SESSION=\"\$(bw unlock --raw)\"}"

work=$(mktemp -d "${XDG_RUNTIME_DIR:?}/sdwa5-cert.XXXXXX")
trap 'rm -rf "$work"' EXIT
chmod 700 "$work"
cd "$work"

cat > ca.cnf <<'EOF'
[req]
distinguished_name = dn
prompt = no

[dn]
O = SdWa5
CN = SdWa5 DSP Root CA

[root]
basicConstraints = critical, CA:TRUE, pathlen:0
keyUsage = critical, keyCertSign, cRLSign
subjectKeyIdentifier = hash
nameConstraints = critical, @permitted

[permitted]
permitted;IP.1 = 10.42.0.0/255.255.255.0
permitted;IP.2 = 192.168.68.0/255.255.252.0
permitted;IP.3 = 127.0.0.0/255.0.0.0
permitted;DNS.1 = sdwa5-dsp
permitted;DNS.2 = .local
permitted;DNS.3 = localhost
permitted;DNS.4 = sdwa5.org
permitted;DNS.5 = .sdwa5.org

[server]
basicConstraints = critical, CA:FALSE
keyUsage = critical, digitalSignature
extendedKeyUsage = serverAuth
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid:always
subjectAltName = IP:10.42.0.1, IP:192.168.68.11, IP:127.0.0.1, DNS:sdwa5-dsp, DNS:sdwa5-dsp.local, DNS:localhost
EOF

item_id() {
	bw list items --search "$1" | jq -r --arg name "$1" '[.[] | select(.name == $name)] | if length == 1 then .[0].id else "" end'
}

# Issues server.crt and server.key from root.crt and root.key. No common name: browsers read only the SANs, and
# OpenSSL would check an IP in the common name as a DNS name against the constraints.
issue_server() {
	openssl ecparam -name prime256v1 -genkey -noout -out server.key
	openssl req -new -key server.key -subj "/O=SdWa5" -out server.csr
	openssl x509 -req \
		-in server.csr \
		-CA root.crt \
		-CAkey root.key \
		-CAcreateserial \
		-extfile ca.cnf \
		-extensions server \
		-days "$SERVER_DAYS" \
		-out server.crt
	openssl verify -CAfile root.crt server.crt
}

download() {
	bw get attachment "$2" --itemid "$1" --output "./$2" >/dev/null
}

replace_attachment() {
	old=$(bw get item "$1" | jq -r --arg name "$2" '.attachments[]? | select(.fileName == $name) | .id')
	if [ -n "$old" ]; then
		bw delete attachment "$old" --itemid "$1" >/dev/null
	fi
	bw create attachment --itemid "$1" --file "$2" >/dev/null
}

case "$MODE" in
init)
	ORGANIZATION=${2:?organization name}
	COLLECTION=${3:?crew collection name}
	for name in "$CA_ITEM" "$CREW_ITEM"; do
		if bw list items --search "$name" | jq -e --arg name "$name" 'any(.[]; .name == $name)' >/dev/null; then
			echo "Vaultwarden already has the item \"$name\". Use renew, or remove it first." >&2
			exit 1
		fi
	done
	organization_id=$(
		bw list organizations \
			| jq -r --arg name "$ORGANIZATION" '.[] | select(.name == $name) | .id'
	)
	collection_id=$(
		bw list collections --organizationid "$organization_id" \
			| jq -r --arg name "$COLLECTION" '.[] | select(.name == $name) | .id'
	)
	if [ -z "$organization_id" ] || [ -z "$collection_id" ]; then
		echo "Organization \"$ORGANIZATION\" or collection \"$COLLECTION\" not found." >&2
		exit 1
	fi

	openssl ecparam -name prime256v1 -genkey -noout -out root.key
	openssl req -x509 -new \
		-key root.key \
		-config ca.cnf \
		-extensions root \
		-days "$ROOT_DAYS" \
		-out root.crt
	issue_server

	ca_id=$(
		bw get template item \
			| jq --arg name "$CA_ITEM" \
				'.type = 2 | .secureNote = {type: 0} | .name = $name | .login = null
				| .notes = "sdwa5-dsp HTTPS: root CA and server certificate. Renew with deploy/vim3/sdwa5-cert.sh renew (docs/vim3.md#certificates in SdWa5/dsp)."' \
			| bw encode \
			| bw create item \
			| jq -r '.id'
	)
	for file in root.crt root.key server.crt server.key; do
		bw create attachment --itemid "$ca_id" --file "$file" >/dev/null
	done

	password=$(bw generate --length 24 --uppercase --lowercase --number)
	cp root.crt sdwa5-root.crt
	notes=$(cat <<'EOF'
Editor: https://192.168.68.11 (wifi SdWa5), https://10.42.0.1 (board on the Deco WAN port), https://sdwa5-dsp.local
Install the attachment sdwa5-root.crt once per device, then the browser shows no warning:
- Android: Settings > Security > Encryption & credentials > Install a certificate > CA certificate. Firefox: turn on "Use third party CA certificates".
- Windows: double-click > Install Certificate > Current User > Trusted Root Certification Authorities.
- Linux: Chrome and Firefox each: Settings > Certificates > Authorities > Import, tick "identify websites".
- iOS: open, install the profile, then General > About > Certificate Trust Settings > on.
Without it: accept the warning once, the login still works. Full steps: docs/vim3.md#crew-devices in SdWa5/dsp.
EOF
)
	crew_id=$(
		bw get template item \
			| jq \
				--arg name "$CREW_ITEM" \
				--arg organization "$organization_id" \
				--arg collection "$collection_id" \
				--arg password "$password" \
				--arg notes "$notes" \
				'.type = 1 | .name = $name | .organizationId = $organization | .collectionIds = [$collection]
				| .notes = $notes
				| .login = {username: "crew", password: $password, uris: [
					{uri: "https://192.168.68.11", match: null},
					{uri: "https://10.42.0.1", match: null},
					{uri: "https://sdwa5-dsp.local", match: null}]}' \
			| bw encode \
			| bw create item \
			| jq -r '.id'
	)
	bw create attachment --itemid "$crew_id" --file sdwa5-root.crt >/dev/null
	bw sync >/dev/null
	echo "Created \"$CA_ITEM\" and \"$CREW_ITEM\"."
	;;
renew)
	ca_id=$(item_id "$CA_ITEM")
	if [ -z "$ca_id" ]; then
		echo "Vaultwarden has no single item \"$CA_ITEM\". Run init first." >&2
		exit 1
	fi
	download "$ca_id" root.crt
	download "$ca_id" root.key
	issue_server
	replace_attachment "$ca_id" server.crt
	replace_attachment "$ca_id" server.key
	bw sync >/dev/null
	echo "Renewed the server certificate in \"$CA_ITEM\". Install it with: $0 install <ssh host>"
	;;
install)
	HOST=${2:?ssh host}
	ca_id=$(item_id "$CA_ITEM")
	download "$ca_id" server.crt
	download "$ca_id" server.key
	scp -q server.crt server.key "$HOST:/tmp/"
	ssh -t "$HOST" '
		sudo install -m 644 -o root -g caddy /tmp/server.crt /etc/caddy/sdwa5-dsp.crt
		sudo install -m 640 -o root -g caddy /tmp/server.key /etc/caddy/sdwa5-dsp.key
		rm -f /tmp/server.crt /tmp/server.key
		sudo systemctl reload caddy
	'
	echo "Installed on $HOST."
	;;
*)
	echo "Unknown mode $MODE, use init, renew or install." >&2
	exit 1
	;;
esac

openssl x509 -in server.crt -noout -enddate -ext subjectAltName
