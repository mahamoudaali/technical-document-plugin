"""Resource limits applied inside the conversion worker process (defence in depth)."""
import os
import resource


def apply(memory_mb=3072, cpu_seconds=600, max_file_mb=256, nofile=256):
    """Best effort: failures to lower a limit are ignored (e.g. already lower)."""
    def lim(which, soft):
        try:
            _, hard = resource.getrlimit(which)
            if hard != resource.RLIM_INFINITY:
                soft = min(soft, hard)
            resource.setrlimit(which, (soft, hard))
        except (ValueError, OSError):
            pass
    if memory_mb:
        lim(resource.RLIMIT_AS, memory_mb * 1024 * 1024)
    if cpu_seconds:
        lim(resource.RLIMIT_CPU, cpu_seconds)
    lim(resource.RLIMIT_FSIZE, max_file_mb * 1024 * 1024)
    lim(resource.RLIMIT_NOFILE, nofile)
    try:
        resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
    except (ValueError, OSError):
        pass
    try:
        os.nice(5)
    except OSError:
        pass
