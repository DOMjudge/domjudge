#include <unistd.h>

int main() {
  // Read only a small part of the input and exit.
  char buf[4096];
  // The `!` is needed to suppress the warn_unused_result warning.
  (void)!read(STDIN_FILENO, buf, sizeof(buf));
  return 0;
}
