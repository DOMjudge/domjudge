#include <iostream>
#include <pthread.h>
#include <ctime>
#include <vector>
#include <chrono>
#include <thread>
#include <sched.h>

double DESIRED_CPU_TIME;

void* thread_function(void*) {
    clock_t start_cpu_time = clock();
    double cpu_time_elapsed = 0.0;

    // This is just a busy loop...
    while (cpu_time_elapsed < DESIRED_CPU_TIME) {
        unsigned long long fib1 = 0, fib2 = 1, temp;
        for (int i = 0; i < 1000000; ++i) {
            temp = fib1;
            fib1 = fib2;
            fib2 += temp;
        }

        clock_t current_cpu_time = clock();
        cpu_time_elapsed = static_cast<double>(current_cpu_time - start_cpu_time) / CLOCKS_PER_SEC;
    }

    return nullptr;
}

int main(int argc, char**argv) {
    int NUM_THREADS = atoi(argv[1]);
    DESIRED_CPU_TIME = (double)(atoi(argv[2]));

    // Pin each thread to its own CPU, round-robin over the CPUs we may run
    // on. Without load balancing, as in an isolated cpuset partition, they
    // would otherwise all stay on the CPU we started on.
    cpu_set_t allowed;
    if (sched_getaffinity(0, sizeof(allowed), &allowed) != 0) {
        perror("sched_getaffinity");
        return 1;
    }
    std::vector<int> cpus;
    for (int cpu = 0; cpu < CPU_SETSIZE; ++cpu) {
        if (CPU_ISSET(cpu, &allowed)) cpus.push_back(cpu);
    }

    std::vector<pthread_t> threads(NUM_THREADS);
    for (int i = 0; i < NUM_THREADS; ++i) {
        cpu_set_t cpuset;
        CPU_ZERO(&cpuset);
        CPU_SET(cpus[i % cpus.size()], &cpuset);

        pthread_attr_t attr;
        pthread_attr_init(&attr);
        pthread_attr_setaffinity_np(&attr, sizeof(cpuset), &cpuset);
        int ret = pthread_create(&threads[i], &attr, thread_function, nullptr);
        pthread_attr_destroy(&attr);
        if (ret != 0) {
            std::cerr << "pthread_create: error " << ret << std::endl;
            return 1;
        }
    }
    for (int i = 0; i < NUM_THREADS; ++i) {
        pthread_join(threads[i], nullptr);
    }

    return 0;
}
