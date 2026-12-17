#!/bin/sh
set -e

HOUR="${STREAK_WARNING_HOUR:-18:00}"
echo "Streak warnings will go out at ${HOUR} (${TZ:-UTC})"

next_streak_warning() {
    local_now=$(date +%s)
    local_target=$(date -d "today ${HOUR}" +%s 2>/dev/null || date -j -f '%H:%M' "${HOUR}" +%s)
    if [ "${local_target}" -le "${local_now}" ]; then
        local_target=$(date -d "tomorrow ${HOUR}" +%s)
    fi
    echo "${local_target}"
}

target=$(next_streak_warning)
while :; do
    now=$(date +%s)
    if [ "${now}" -ge "${target}" ]; then
        php /app/bin/console app:warn-about-streaks-at-risk --no-interaction || \
            echo "Streak warnings failed; next check tomorrow"
        target=$(next_streak_warning)
    fi

    php /app/bin/console app:event-workflows:run --no-interaction || \
        echo "Event workflow check reported an error"
    now=$(date +%s)
    delay=$((target - now))
    next_minute=$((60 - (now % 60)))
    if [ "${next_minute}" -lt "${delay}" ]; then
        delay=${next_minute}
    fi
    case "${SMS_REMINDERS_ENABLED:-0}" in
        1|true|yes|on)
            php /app/bin/console app:sms-reminders:run --no-interaction || \
                echo "SMS reminders check reported an error"
            now=$(date +%s)
            delay=$((target - now))
            next_minute=$((60 - (now % 60)))
            if [ "${next_minute}" -lt "${delay}" ]; then
                delay=${next_minute}
            fi
            ;;
    esac
    if [ "${delay}" -gt 0 ]; then
        sleep "${delay}"
    fi
done
