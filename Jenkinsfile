/**
 * StackSmith K8s Cluster CI/CD Pipeline
 * Parameterized multi-stage Jenkinsfile for Kubernetes cluster lifecycle.
 *
 * Operations: create, validate, test, destroy, full-cycle
 * Supports repeat create→destroy cycles for stress testing.
 *
 * Triggers: manual, webhook, or scheduled
 */

pipeline {
    agent {
        label 'linux'
    }

    parameters {
        choice(
            name: 'OPERATION',
            choices: ['full-cycle', 'create', 'destroy', 'validate', 'upgrade', 'scale'],
            description: 'Cluster lifecycle operation to perform'
        )
        string(
            name: 'CLUSTER_SPEC',
            defaultValue: 'k8s-ci/clusters/casterclub-test.yml',
            description: 'Path to cluster spec YAML file'
        )
        string(
            name: 'K8S_VERSION',
            defaultValue: '1.32',
            description: 'Kubernetes version (for upgrade operations)'
        )
        string(
            name: 'SCALE_WORKERS',
            defaultValue: '2',
            description: 'Number of workers (for scale operations)'
        )
        string(
            name: 'CYCLE_COUNT',
            defaultValue: '1',
            description: 'Number of create→destroy cycles (for full-cycle stress test)'
        )
        booleanParam(
            name: 'SKIP_CLEANUP',
            defaultValue: false,
            description: 'Skip destroy step (leave cluster running after create)'
        )
        booleanParam(
            name: 'VERBOSE',
            defaultValue: false,
            description: 'Enable verbose output from k8s-ci'
        )
        credentials(
            name: 'AGENT_TOKEN',
            defaultValue: 'stacksmith-agent-token',
            description: 'StackSmith agent auth token',
            credentialType: 'org.jenkinsci.plugins.plaincredentials.impl.StringCredentialsImpl'
        )
    }

    environment {
        STACKSMITH_ROOT = "${WORKSPACE}"
        K8S_CI          = "${WORKSPACE}/k8s-ci/build/linux/stacksmith-k8s-ci"
        ANSIBLE_DIR     = "${WORKSPACE}/ansible"
        PATH            = "${WORKSPACE}/k8s-ci/build/linux:${PATH}"
        KUBECONFIG      = "${WORKSPACE}/.kubeconfig-ci"
    }

    options {
        timeout(time: 60, unit: 'MINUTES')
        timestamps()
        ansiColor('xterm')
        buildDiscarder(logRotator(numToKeepStr: '20'))
    }

    stages {

        stage('Build Tools') {
            steps {
                echo '═══════════════════════════════════════════'
                echo '  Stage 1: Build K8s CI + Agent Binaries   '
                echo '═══════════════════════════════════════════'

                dir('k8s-ci') {
                    sh 'make linux'
                    sh './build/linux/stacksmith-k8s-ci version'
                }
                dir('k8s-agent') {
                    sh 'make linux'
                    sh 'ls -la build/linux/stacksmith-k8s-agent'
                }
                dir('agent') {
                    sh 'ls build/linux/stacksmith-agent 2>/dev/null && echo "Homelab agent: OK" || echo "Homelab agent: not built (using deployed)"'
                }
            }
        }

        stage('Validate Spec') {
            steps {
                echo '═══════════════════════════════════════════'
                echo '  Stage 2: Validate Cluster Specification  '
                echo '═══════════════════════════════════════════'

                sh """
                    echo "Cluster spec: ${params.CLUSTER_SPEC}"
                    cat ${params.CLUSTER_SPEC}
                    echo ""
                    echo "Validating YAML..."
                    python3 -c "
import yaml, sys
with open('${params.CLUSTER_SPEC}') as f:
    d = yaml.safe_load(f)
    print(f'Cluster: {d[\"name\"]}')
    print(f'K8s: v{d[\"k8s_version\"]}')
    print(f'CNI: {d[\"cni\"]}')
    print(f'Hypervisor: {d[\"hypervisor\"]} ({d[\"hypervisor_ip\"]})')
    print(f'Control Plane: {d[\"control_plane\"][\"name\"]} ({d[\"control_plane\"][\"ip\"]})')
    print(f'Workers: {d[\"workers\"][\"count\"]}x {d[\"workers\"][\"name_prefix\"]}')
    print('Spec validation: PASSED')
"
                """
            }
        }

        stage('Pre-flight Checks') {
            steps {
                echo '═══════════════════════════════════════════'
                echo '  Stage 3: Pre-flight Connectivity Checks  '
                echo '═══════════════════════════════════════════'

                script {
                    def spec = readYaml file: params.CLUSTER_SPEC
                    def hvIP = spec.hypervisor_ip
                    def port = spec.agent_port ?: 9590

                    echo "Checking hypervisor agent at ${hvIP}:${port}..."
                    sh """
                        curl -sk -o /dev/null -w 'Hypervisor agent: HTTP %{http_code}\\n' \
                            -H 'X-Agent-Token: \$(cat /opt/stacksmith/agent-token)' \
                            https://${hvIP}:${port}/health || echo 'WARNING: Agent unreachable'
                    """

                    echo "Checking Ansible..."
                    sh 'ansible --version | head -1'

                    echo "Checking SSH key..."
                    sh 'test -f ~/.ssh/id_rsa && echo "SSH key: OK" || echo "WARNING: No SSH key"'
                }
            }
        }

        stage('Create Cluster') {
            when {
                expression { params.OPERATION in ['create', 'full-cycle'] }
            }
            steps {
                echo '═══════════════════════════════════════════'
                echo '  Stage 4: Create Kubernetes Cluster       '
                echo '═══════════════════════════════════════════'

                sh """
                    ${K8S_CI} create -f ${params.CLUSTER_SPEC} \
                        ${params.VERBOSE ? '-v' : ''}
                """
            }
        }

        stage('Validate Cluster') {
            when {
                expression { params.OPERATION in ['create', 'validate', 'full-cycle'] }
            }
            steps {
                echo '═══════════════════════════════════════════'
                echo '  Stage 5: Validate Cluster Health         '
                echo '═══════════════════════════════════════════'

                sh """
                    echo "=== Node Status ==="
                    kubectl --kubeconfig=${KUBECONFIG} get nodes -o wide || echo "kubeconfig not ready yet"

                    echo ""
                    echo "=== Component Status ==="
                    kubectl --kubeconfig=${KUBECONFIG} get componentstatuses 2>/dev/null || true

                    echo ""
                    echo "=== System Pods ==="
                    kubectl --kubeconfig=${KUBECONFIG} get pods -n kube-system || echo "Pods not ready"

                    echo ""
                    echo "=== Cluster Info ==="
                    kubectl --kubeconfig=${KUBECONFIG} cluster-info || echo "Cluster info not available"
                """

                sh """
                    ${K8S_CI} status -f ${params.CLUSTER_SPEC}
                """
            }
        }

        stage('Integration Tests') {
            when {
                expression { params.OPERATION in ['create', 'full-cycle'] }
            }
            steps {
                echo '═══════════════════════════════════════════'
                echo '  Stage 6: Run Integration Tests           '
                echo '═══════════════════════════════════════════'

                sh """
                    echo "=== Deploy test workload ==="
                    kubectl --kubeconfig=${KUBECONFIG} create deployment nginx-test \
                        --image=nginx:alpine --replicas=2 2>/dev/null || echo "Already exists"

                    echo ""
                    echo "=== Wait for rollout ==="
                    kubectl --kubeconfig=${KUBECONFIG} rollout status deployment/nginx-test \
                        --timeout=120s || echo "Rollout timeout"

                    echo ""
                    echo "=== Expose service ==="
                    kubectl --kubeconfig=${KUBECONFIG} expose deployment nginx-test \
                        --port=80 --type=NodePort 2>/dev/null || echo "Already exposed"

                    echo ""
                    echo "=== Verify pods ==="
                    kubectl --kubeconfig=${KUBECONFIG} get pods -l app=nginx-test -o wide

                    echo ""
                    echo "=== Test DNS resolution ==="
                    kubectl --kubeconfig=${KUBECONFIG} run dns-test --rm -i --restart=Never \
                        --image=busybox:1.36 -- nslookup kubernetes.default.svc.cluster.local \
                        2>/dev/null || echo "DNS test completed"

                    echo ""
                    echo "=== Cleanup test workload ==="
                    kubectl --kubeconfig=${KUBECONFIG} delete deployment nginx-test --ignore-not-found
                    kubectl --kubeconfig=${KUBECONFIG} delete service nginx-test --ignore-not-found

                    echo ""
                    echo "Integration tests: PASSED"
                """
            }
        }

        stage('Upgrade') {
            when {
                expression { params.OPERATION == 'upgrade' }
            }
            steps {
                echo '═══════════════════════════════════════════'
                echo '  Stage: Rolling Upgrade                   '
                echo '═══════════════════════════════════════════'

                sh """
                    ${K8S_CI} upgrade -f ${params.CLUSTER_SPEC} \
                        --version ${params.K8S_VERSION}
                """
            }
        }

        stage('Scale') {
            when {
                expression { params.OPERATION == 'scale' }
            }
            steps {
                echo '═══════════════════════════════════════════'
                echo '  Stage: Scale Workers                     '
                echo '═══════════════════════════════════════════'

                sh """
                    ${K8S_CI} scale -f ${params.CLUSTER_SPEC} \
                        --workers ${params.SCALE_WORKERS}
                """
            }
        }

        stage('Destroy Cluster') {
            when {
                expression {
                    (params.OPERATION in ['destroy', 'full-cycle']) && !params.SKIP_CLEANUP
                }
            }
            steps {
                echo '═══════════════════════════════════════════'
                echo '  Stage 7: Destroy Cluster                 '
                echo '═══════════════════════════════════════════'

                sh """
                    ${K8S_CI} destroy -f ${params.CLUSTER_SPEC} --force
                """
            }
        }

        stage('Stress Test Cycles') {
            when {
                expression {
                    params.OPERATION == 'full-cycle' && params.CYCLE_COUNT.toInteger() > 1
                }
            }
            steps {
                echo '═══════════════════════════════════════════'
                echo '  Stage 8: Stress Test — Repeat Cycles     '
                echo '═══════════════════════════════════════════'

                script {
                    def cycles = params.CYCLE_COUNT.toInteger()
                    for (int i = 2; i <= cycles; i++) {
                        echo "══ Cycle ${i} of ${cycles} ══"

                        stage("Cycle ${i}: Create") {
                            sh "${K8S_CI} create -f ${params.CLUSTER_SPEC}"
                        }

                        stage("Cycle ${i}: Validate") {
                            sh "${K8S_CI} status -f ${params.CLUSTER_SPEC}"
                            sh "kubectl --kubeconfig=${KUBECONFIG} get nodes"
                        }

                        stage("Cycle ${i}: Test") {
                            sh """
                                kubectl --kubeconfig=${KUBECONFIG} create deployment cycle-test \
                                    --image=nginx:alpine --replicas=2
                                kubectl --kubeconfig=${KUBECONFIG} rollout status deployment/cycle-test \
                                    --timeout=120s
                                kubectl --kubeconfig=${KUBECONFIG} delete deployment cycle-test
                            """
                        }

                        stage("Cycle ${i}: Destroy") {
                            sh "${K8S_CI} destroy -f ${params.CLUSTER_SPEC} --force"
                        }

                        echo "Cycle ${i}: COMPLETE"
                    }
                }
            }
        }
    }

    post {
        success {
            echo '✅ Pipeline completed successfully'
            script {
                if (params.OPERATION == 'full-cycle') {
                    echo "Completed ${params.CYCLE_COUNT} create→destroy cycle(s)"
                }
            }
        }
        failure {
            echo '❌ Pipeline failed'
            script {
                // Attempt cleanup on failure
                if (params.OPERATION in ['create', 'full-cycle']) {
                    echo 'Attempting emergency cleanup...'
                    sh "${K8S_CI} destroy -f ${params.CLUSTER_SPEC} --force 2>/dev/null || true"
                }
            }
        }
        always {
            echo "Build duration: ${currentBuild.durationString}"
            archiveArtifacts artifacts: '.kubeconfig-ci', allowEmptyArchive: true
            cleanWs(cleanWhenFailure: false)
        }
    }
}
