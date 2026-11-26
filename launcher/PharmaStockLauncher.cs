using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Net.Sockets;
using System.Reflection;
using System.Threading;
using System.Windows.Forms;

[assembly: AssemblyTitle("PharmaStock")]
[assembly: AssemblyDescription("Logiciel de Gestion de Stock d'Officine de Pharmacie — Conformité DPML Cameroun")]
[assembly: AssemblyCompany("PharmaStock Officine")]
[assembly: AssemblyProduct("PharmaStock")]
[assembly: AssemblyVersion("1.0.0.0")]
[assembly: AssemblyFileVersion("1.0.0.0")]

namespace PharmaStockLauncher
{
    public class MainForm : Form
    {
        private readonly string appDir;
        private readonly Dictionary<string, string> iniConfig = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
        private string phpExe = "";
        private string mysqldExe = "";
        private string mysqlIni = "";
        private int dbPort = 3306;
        private int appPort = 8080;

        private Process phpProcess = null;
        private Process mysqlProcess = null;
        private bool startedMysqlByUs = false;
        private bool allowRealExit = false;

        private Label lblStatusMysql;
        private Label lblStatusPhp;
        private Label lblInfoUrl;
        private Button btnOpenApp;
        private Button btnBackup;
        private NotifyIcon trayIcon;
        private System.Windows.Forms.Timer healthTimer;

        public MainForm()
        {
            appDir = AppDomain.CurrentDomain.BaseDirectory.TrimEnd(Path.DirectorySeparatorChar);
            LoadIniConfig();
            DetectRuntimePaths();
            BuildUi();

            Shown += (s, e) => StartServicesAndOpenApp();
            FormClosing += OnMainFormClosing;
        }

        private void LoadIniConfig()
        {
            string iniFile = Path.Combine(appDir, "config", "pharmastock.ini");
            if (File.Exists(iniFile))
            {
                foreach (string raw in File.ReadAllLines(iniFile))
                {
                    string line = raw.Trim();
                    if (line.Length == 0 || line.StartsWith(";") || line.StartsWith("#")) continue;
                    int eq = line.IndexOf('=');
                    if (eq > 0)
                    {
                        iniConfig[line.Substring(0, eq).Trim()] = line.Substring(eq + 1).Trim();
                    }
                }
            }

            int p;
            if (iniConfig.ContainsKey("DB_PORT") && int.TryParse(iniConfig["DB_PORT"], out p)) dbPort = p;
            if (iniConfig.ContainsKey("APP_PORT") && int.TryParse(iniConfig["APP_PORT"], out p)) appPort = p;
        }

        private void DetectRuntimePaths()
        {
            if (iniConfig.ContainsKey("PHP_PATH") && File.Exists(iniConfig["PHP_PATH"]))
                phpExe = iniConfig["PHP_PATH"];

            if (iniConfig.ContainsKey("MYSQLD_PATH") && File.Exists(iniConfig["MYSQLD_PATH"]))
                mysqldExe = iniConfig["MYSQLD_PATH"];

            // Recherche portable locale d'abord (ex: dossier runtime\ embarqué), puis XAMPP sur C:, D:, E:
            string[] roots = new string[] {
                Path.Combine(appDir, "runtime"),
                @"C:\xampp",
                @"D:\xampp",
                @"E:\xampp"
            };

            foreach (string r in roots)
            {
                if (string.IsNullOrEmpty(phpExe))
                {
                    string candPhp = Path.Combine(r, "php", "php.exe");
                    if (File.Exists(candPhp)) phpExe = candPhp;
                }
                if (string.IsNullOrEmpty(mysqldExe))
                {
                    string candMysql = Path.Combine(r, "mysql", "bin", "mysqld.exe");
                    if (File.Exists(candMysql))
                    {
                        mysqldExe = candMysql;
                        string candIni = Path.Combine(r, "mysql", "bin", "my.ini");
                        if (File.Exists(candIni)) mysqlIni = candIni;
                    }
                }
            }

            if (string.IsNullOrEmpty(phpExe)) phpExe = "php.exe";
        }

        private void BuildUi()
        {
            Text = "PharmaStock v1.0 — Console Officine";
            Size = new Size(500, 355);
            FormBorderStyle = FormBorderStyle.FixedSingle;
            MaximizeBox = false;
            StartPosition = FormStartPosition.CenterScreen;
            BackColor = Color.FromArgb(248, 250, 252);

            string icoPath = Path.Combine(appDir, "assets", "PharmaStock.ico");
            if (File.Exists(icoPath))
            {
                Icon = new Icon(icoPath);
            }

            Panel header = new Panel
            {
                Dock = DockStyle.Top,
                Height = 76,
                BackColor = Color.FromArgb(24, 32, 44)
            };

            Label lblTitle = new Label
            {
                Text = "PHARMASTOCK",
                ForeColor = Color.White,
                Font = new Font("Segoe UI", 15f, FontStyle.Bold),
                Location = new Point(20, 15),
                AutoSize = true
            };

            Label lblSub = new Label
            {
                Text = "Gestion de stock d'officine et conformité DPML — Poste local",
                ForeColor = Color.FromArgb(203, 213, 225),
                Font = new Font("Segoe UI", 9f, FontStyle.Regular),
                Location = new Point(21, 45),
                AutoSize = true
            };
            header.Controls.Add(lblTitle);
            header.Controls.Add(lblSub);
            Controls.Add(header);

            Panel card = new Panel
            {
                Location = new Point(20, 92),
                Size = new Size(444, 108),
                BackColor = Color.White,
                BorderStyle = BorderStyle.FixedSingle
            };

            lblStatusMysql = new Label
            {
                Text = "Base de données MySQL : vérification en cours...",
                Font = new Font("Segoe UI", 9.2f, FontStyle.Bold),
                ForeColor = Color.FromArgb(51, 65, 85),
                Location = new Point(14, 14),
                AutoSize = true
            };

            lblStatusPhp = new Label
            {
                Text = "Serveur applicatif PharmaStock : démarrage...",
                Font = new Font("Segoe UI", 9.2f, FontStyle.Bold),
                ForeColor = Color.FromArgb(51, 65, 85),
                Location = new Point(14, 42),
                AutoSize = true
            };

            lblInfoUrl = new Label
            {
                Text = string.Format("Adresse locale : http://127.0.0.1:{0}  (fonctionnement hors-ligne)", appPort),
                Font = new Font("Segoe UI", 8.8f, FontStyle.Regular),
                ForeColor = Color.FromArgb(100, 116, 139),
                Location = new Point(14, 72),
                AutoSize = true
            };

            card.Controls.Add(lblStatusMysql);
            card.Controls.Add(lblStatusPhp);
            card.Controls.Add(lblInfoUrl);
            Controls.Add(card);

            btnOpenApp = new Button
            {
                Text = "Ouvrir l'application PharmaStock",
                Location = new Point(20, 214),
                Size = new Size(444, 40),
                BackColor = Color.FromArgb(28, 74, 56),
                ForeColor = Color.White,
                FlatStyle = FlatStyle.Flat,
                Font = new Font("Segoe UI", 10f, FontStyle.Bold),
                Cursor = Cursors.Hand
            };
            btnOpenApp.FlatAppearance.BorderSize = 0;
            btnOpenApp.Click += (s, e) => OpenApplicationWindow();
            Controls.Add(btnOpenApp);

            btnBackup = new Button
            {
                Text = "Sauvegarder la base (SQL)",
                Location = new Point(20, 266),
                Size = new Size(215, 34),
                BackColor = Color.White,
                ForeColor = Color.FromArgb(30, 41, 59),
                FlatStyle = FlatStyle.Flat,
                Font = new Font("Segoe UI", 9f, FontStyle.Regular),
                Cursor = Cursors.Hand
            };
            btnBackup.Click += (s, e) => RunBackupNow(true);
            Controls.Add(btnBackup);

            Button btnOpenBackups = new Button
            {
                Text = "Dossier sauvegardes",
                Location = new Point(245, 266),
                Size = new Size(132, 34),
                BackColor = Color.White,
                ForeColor = Color.FromArgb(30, 41, 59),
                FlatStyle = FlatStyle.Flat,
                Font = new Font("Segoe UI", 9f, FontStyle.Regular),
                Cursor = Cursors.Hand
            };
            btnOpenBackups.Click += (s, e) => {
                string bDir = Path.Combine(appDir, "backups");
                Directory.CreateDirectory(bDir);
                Process.Start("explorer.exe", bDir);
            };
            Controls.Add(btnOpenBackups);

            Button btnQuit = new Button
            {
                Text = "Quitter",
                Location = new Point(386, 266),
                Size = new Size(78, 34),
                BackColor = Color.White,
                ForeColor = Color.FromArgb(51, 65, 85),
                FlatStyle = FlatStyle.Flat,
                Font = new Font("Segoe UI", 9f, FontStyle.Regular),
                Cursor = Cursors.Hand
            };
            btnQuit.Click += (s, e) => {
                allowRealExit = true;
                Close();
            };
            Controls.Add(btnQuit);

            // Icône dans la zone de notification Windows (System Tray)
            ContextMenu trayMenu = new ContextMenu();
            trayMenu.MenuItems.Add("Ouvrir PharmaStock", (s, e) => OpenApplicationWindow());
            trayMenu.MenuItems.Add("Afficher la console de contrôle", (s, e) => { Show(); WindowState = FormWindowState.Normal; Activate(); });
            trayMenu.MenuItems.Add("Sauvegarder maintenant", (s, e) => RunBackupNow(true));
            trayMenu.MenuItems.Add("-");
            trayMenu.MenuItems.Add("Quitter PharmaStock", (s, e) => { allowRealExit = true; Close(); });

            trayIcon = new NotifyIcon
            {
                Text = "PharmaStock — Gestion d'Officine",
                Icon = this.Icon ?? SystemIcons.Application,
                ContextMenu = trayMenu,
                Visible = true
            };
            trayIcon.DoubleClick += (s, e) => OpenApplicationWindow();

            healthTimer = new System.Windows.Forms.Timer { Interval = 4000 };
            healthTimer.Tick += (s, e) => RefreshStatusLabels();
            healthTimer.Start();
        }

        private bool IsPortOpen(int port)
        {
            try
            {
                using (TcpClient client = new TcpClient())
                {
                    IAsyncResult ar = client.BeginConnect("127.0.0.1", port, null, null);
                    bool ok = ar.AsyncWaitHandle.WaitOne(TimeSpan.FromMilliseconds(350));
                    if (!ok) return false;
                    client.EndConnect(ar);
                    return true;
                }
            }
            catch
            {
                return false;
            }
        }

        private void StartServicesAndOpenApp()
        {
            Application.DoEvents();

            // 1. Démarrer MySQL si nécessaire
            if (!IsPortOpen(dbPort) && !string.IsNullOrEmpty(mysqldExe) && File.Exists(mysqldExe))
            {
                try
                {
                    ProcessStartInfo psiMysql = new ProcessStartInfo
                    {
                        FileName = mysqldExe,
                        Arguments = !string.IsNullOrEmpty(mysqlIni) ? string.Format("--defaults-file=\"{0}\"", mysqlIni) : "",
                        WorkingDirectory = Path.GetDirectoryName(mysqldExe),
                        UseShellExecute = false,
                        CreateNoWindow = true
                    };
                    mysqlProcess = Process.Start(psiMysql);
                    startedMysqlByUs = true;

                    for (int i = 0; i < 16; i++)
                    {
                        if (IsPortOpen(dbPort)) break;
                        Thread.Sleep(350);
                        Application.DoEvents();
                    }
                }
                catch (Exception ex)
                {
                    MessageBox.Show("Impossible de démarrer MySQL automatiquement : " + ex.Message, "PharmaStock", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                }
            }

            // 2. Démarrer le serveur PHP embarqué sécurisé par router.php
            if (!IsPortOpen(appPort))
            {
                try
                {
                    string routerPath = Path.Combine(appDir, "router.php");
                    string args = string.Format("-S 127.0.0.1:{0} -t \"{1}\" \"{2}\"", appPort, appDir, routerPath);
                    ProcessStartInfo psiPhp = new ProcessStartInfo
                    {
                        FileName = phpExe,
                        Arguments = args,
                        WorkingDirectory = appDir,
                        UseShellExecute = false,
                        CreateNoWindow = true
                    };
                    phpProcess = Process.Start(psiPhp);

                    for (int i = 0; i < 12; i++)
                    {
                        if (IsPortOpen(appPort)) break;
                        Thread.Sleep(250);
                        Application.DoEvents();
                    }
                }
                catch (Exception ex)
                {
                    MessageBox.Show(
                        "Impossible de démarrer le moteur PHP (" + phpExe + ").\nVérifiez que XAMPP est installé ou configurez PHP_PATH dans config\\pharmastock.ini.\n\nDétail : " + ex.Message,
                        "Erreur de démarrage PharmaStock",
                        MessageBoxButtons.OK,
                        MessageBoxIcon.Error
                    );
                }
            }

            RefreshStatusLabels();

            // 3. Sauvegarde quotidienne automatique silencieuse (ENF-06)
            RunBackupNow(false);

            // 4. Ouvrir la fenêtre dédiée PharmaStock
            if (IsPortOpen(appPort))
            {
                OpenApplicationWindow();
            }
        }

        private void RefreshStatusLabels()
        {
            bool mysqlUp = IsPortOpen(dbPort);
            bool phpUp = IsPortOpen(appPort);

            lblStatusMysql.Text = mysqlUp
                ? string.Format("Base de données MySQL : en ligne (Port {0})", dbPort)
                : string.Format("Base de données MySQL : hors ligne (Port {0})", dbPort);
            lblStatusMysql.ForeColor = mysqlUp ? Color.FromArgb(28, 74, 56) : Color.FromArgb(127, 29, 29);

            lblStatusPhp.Text = phpUp
                ? string.Format("Moteur PharmaStock : actif (Port {0})", appPort)
                : "Moteur PharmaStock : arrêté";
            lblStatusPhp.ForeColor = phpUp ? Color.FromArgb(28, 74, 56) : Color.FromArgb(127, 29, 29);
        }

        public void OpenApplicationWindow()
        {
            string url = string.Format("http://127.0.0.1:{0}/", appPort);

            string[] appBrowsers = new string[] {
                @"C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe",
                @"C:\Program Files\Microsoft\Edge\Application\msedge.exe",
                @"C:\Program Files\Google\Chrome\Application\chrome.exe",
                @"C:\Program Files (x86)\Google\Chrome\Application\chrome.exe"
            };

            foreach (string browser in appBrowsers)
            {
                if (File.Exists(browser))
                {
                    Process.Start(new ProcessStartInfo
                    {
                        FileName = browser,
                        Arguments = string.Format("--app=\"{0}\" --window-size=1360,860", url),
                        UseShellExecute = true
                    });
                    return;
                }
            }

            Process.Start(new ProcessStartInfo { FileName = url, UseShellExecute = true });
        }

        private void RunBackupNow(bool interactive)
        {
            try
            {
                string cliScript = Path.Combine(appDir, "cli_backup.php");
                if (!File.Exists(cliScript) || !File.Exists(phpExe)) return;

                ProcessStartInfo psi = new ProcessStartInfo
                {
                    FileName = phpExe,
                    Arguments = string.Format("\"{0}\"{1}", cliScript, interactive ? " --force" : ""),
                    WorkingDirectory = appDir,
                    UseShellExecute = false,
                    CreateNoWindow = true,
                    RedirectStandardOutput = true,
                    RedirectStandardError = true
                };
                using (Process p = Process.Start(psi))
                {
                    string stdout = p.StandardOutput.ReadToEnd();
                    string stderr = p.StandardError.ReadToEnd();
                    p.WaitForExit(8000);
                    if (interactive)
                    {
                        if (p.ExitCode == 0)
                            MessageBox.Show(stdout.Trim(), "Sauvegarde SQL PharmaStock", MessageBoxButtons.OK, MessageBoxIcon.Information);
                        else
                            MessageBox.Show("Erreur sauvegarde : " + stderr, "PharmaStock", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                    }
                }
            }
            catch (Exception ex)
            {
                if (interactive)
                    MessageBox.Show("Erreur sauvegarde : " + ex.Message, "PharmaStock", MessageBoxButtons.OK, MessageBoxIcon.Warning);
            }
        }

        private void OnMainFormClosing(object sender, FormClosingEventArgs e)
        {
            if (e.CloseReason == CloseReason.UserClosing && !allowRealExit)
            {
                e.Cancel = true;
                Hide();
                trayIcon.ShowBalloonTip(2500, "PharmaStock reste actif", "Le serveur local continue de tourner en arrière-plan. Utilisez le bouton Quitter pour l'arrêter.", ToolTipIcon.Info);
                return;
            }

            healthTimer.Stop();
            trayIcon.Visible = false;

            // Sauvegarde automatique quotidienne avant fermeture (ENF-06)
            RunBackupNow(false);

            try
            {
                if (phpProcess != null && !phpProcess.HasExited)
                {
                    phpProcess.Kill();
                }
            }
            catch { }

            // On laisse MySQL actif s'il était déjà démarré avant nous ; si c'est nous qui l'avons lancé, arrêt propre via mysqladmin si présent
            if (startedMysqlByUs && mysqlProcess != null && !mysqlProcess.HasExited)
            {
                try
                {
                    string mysqlAdmin = Path.Combine(Path.GetDirectoryName(mysqldExe), "mysqladmin.exe");
                    if (File.Exists(mysqlAdmin))
                    {
                        ProcessStartInfo psiStop = new ProcessStartInfo
                        {
                            FileName = mysqlAdmin,
                            Arguments = string.Format("-u root -P {0} shutdown", dbPort),
                            UseShellExecute = false,
                            CreateNoWindow = true
                        };
                        using (Process ps = Process.Start(psiStop)) { ps.WaitForExit(4000); }
                    }
                }
                catch { }
            }
        }

        [STAThread]
        static void Main()
        {
            bool createdNew;
            using (Mutex mutex = new Mutex(true, "Global\\PharmaStockOfficineLauncherMutex", out createdNew))
            {
                Application.EnableVisualStyles();
                Application.SetCompatibleTextRenderingDefault(false);

                if (!createdNew)
                {
                    // Déjà en cours : ouvrir directement une fenêtre applicative vers le serveur existant
                    MainForm temp = new MainForm();
                    temp.OpenApplicationWindow();
                    return;
                }

                Application.Run(new MainForm());
            }
        }
    }
}
