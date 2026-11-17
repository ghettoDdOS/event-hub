trap 'if [[ "$BASH_COMMAND" == *install-step.php* && ${stage:-0} -ge 8 ]]; then
    printf "%s\n" "TEST_INTERRUPT_AFTER_VENDOR_STEP"
    kill -TERM "$BASHPID"
fi' DEBUG
