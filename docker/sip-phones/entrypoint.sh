#!/bin/sh
# Writes the phone's config from the environment, then runs it in the foreground.
set -eu
: "${SIP_DOMAIN:?}" "${SIP_USER:?}" "${SIP_PASSWORD:?set the password of extension ${SIP_USER} in .env.sip-phones}"
umask 077
mkdir -p /root/.baresip
# Cloudonix takes SIP over UDP only. A REGISTER every 30 s also keeps the NAT path open, so calls can reach the phone.
printf '<sip:%s@%s;transport=udp>;auth_user=%s;auth_pass=%s;regint=%s;answermode=auto;dtmfmode=info;audio_codecs=opus/48000/2,pcmu/8000/1,pcma/8000/1\n' \
    "$SIP_USER" "$SIP_DOMAIN" "$SIP_USER" "$SIP_PASSWORD" "${SIP_REGINT:-30}" > /root/.baresip/accounts
cat > /root/.baresip/config <<CONF
module_path /usr/lib/baresip/modules
module stdio.so
module g711.so
module opus.so
module ausine.so
module aufile.so
module uuid.so
module stun.so
module_app account.so
module_app menu.so
audio_source ausine,${TONE_HZ:-500}
audio_player aufile,/recordings/${SIP_USER}-heard.wav
audio_alert aufile,/dev/null
audio_srate 8000-48000
ausrc_srate 48000
ausrc_channels 1
audio_channels 1-2
rtp_ports ${RTP_PORTS:-10000-10100}
sip_listen 0.0.0.0:${SIP_PORT:-5060}
call_max_calls ${MAX_CALLS:-4}
CONF
: > /root/.baresip/contacts
# The phone has no limit on call length of its own: hang up CALL_MAX_SECONDS after a call is established.
rm -f /tmp/keys; mkfifo /tmp/keys
exec 3<>/tmp/keys
timer=
stdbuf -oL baresip -4 -f /root/.baresip "$@" <&3 2>&1 | while IFS= read -r line; do
    printf '%s\n' "$line"
    case $line in
        *"Call established"*) (sleep "${CALL_MAX_SECONDS:-120}"; echo "call limit reached, hanging up"; echo /hangupall >&3) & timer=$! ;;
        *" terminated (duration"*) [ -z "$timer" ] || kill "$timer" 2>/dev/null || true; timer= ;;
    esac
done
