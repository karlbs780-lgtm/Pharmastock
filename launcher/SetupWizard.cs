using System;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.IO.Compression;
using System.Reflection;
using System.Windows.Forms;

[assembly: AssemblyTitle("Installateur PharmaStock v1.0")]
[assembly: AssemblyDescription("Assistant d'installation du logiciel PharmaStock pour Windows 10/11")]
[assembly: AssemblyProduct("PharmaStock Setup")]
[assembly: AssemblyVersion("1.0.0.0")]

namespace PharmaStockSetup
{
    public class SetupForm : Form
    {
        private TextBox txtInstallDir;
        private TextBox txtXamppDir;
        private CheckBox chkDesktopShortcut;
        private CheckBox chkStartMenuShortcut;
        private CheckBox chkLaunchNow;
        private Label lblPrereqStatus;
        private Button btnInstall;
        private ProgressBar progressBar;

        public SetupForm()
        {
            Text = "Installation de PharmaStock v1.0 (Windows 10 / 11)";
            Size = new Size(560, 445);
            FormBorderStyle = FormBorderStyle.FixedDialog;
            MaximizeBox = false;
            StartPosition = FormStartPosition.CenterScreen;
            BackColor = Color.FromArgb(248, 250, 252);
            Icon = Icon.ExtractAssociatedIcon(Application.ExecutablePath);

            Panel banner = new Panel
            {
                Dock = DockStyle.Top,
                Height = 82,
                BackColor = Color.FromArgb(24, 32, 44)
            };
            Label lblTitle = new Label
            {
                Text = "Assistant d'installation — PharmaStock v1.0",
                ForeColor = Color.White,
                Font = new Font("Segoe UI", 14f, FontStyle.Bold),
                Location = new Point(20, 16),
                AutoSize = true
            };
            Label lblSub = new Label
            {
                Text = "Logiciel de gestion de stock d'officine de pharmacie (PHP & MySQL — DPML)",
                ForeColor = Color.FromArgb(203, 213, 225),
                Font = new Font("Segoe UI", 9f),
                Location = new Point(22, 47),
                AutoSize = true
            };
            banner.Controls.Add(lblTitle);
            banner.Controls.Add(lblSub);
            Controls.Add(banner);

            Label lblDir = new Label
            {
                Text = "Dossier d'installation du logiciel :",
                Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
                Location = new Point(22, 100),
                AutoSize = true
            };
            Controls.Add(lblDir);

            string defaultDir = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "Programs", "PharmaStock");
            txtInstallDir = new TextBox
            {
                Text = defaultDir,
                Location = new Point(22, 123),
                Size = new Size(410, 26),
                Font = new Font("Segoe UI", 9.5f)
            };
            Controls.Add(txtInstallDir);

            Button btnBrowseDir = new Button
            {
                Text = "Parcourir...",
                Location = new Point(440, 121),
                Size = new Size(90, 28),
                FlatStyle = FlatStyle.System
            };
            btnBrowseDir.Click += (s, e) => {
                using (FolderBrowserDialog fbd = new FolderBrowserDialog())
                {
                    fbd.SelectedPath = txtInstallDir.Text;
                    if (fbd.ShowDialog() == DialogResult.OK) txtInstallDir.Text = Path.Combine(fbd.SelectedPath, "PharmaStock");
                }
            };
            Controls.Add(btnBrowseDir);

            Label lblXampp = new Label
            {
                Text = "Dossier du moteur local XAMPP (PHP + MySQL) :",
                Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
                Location = new Point(22, 162),
                AutoSize = true
            };
            Controls.Add(lblXampp);

            string detectedXampp = DetectXamppFolder();
            txtXamppDir = new TextBox
            {
                Text = detectedXampp,
                Location = new Point(22, 185),
                Size = new Size(410, 26),
                Font = new Font("Segoe UI", 9.5f)
            };
            txtXamppDir.TextChanged += (s, e) => CheckXamppStatus();
            Controls.Add(txtXamppDir);

            Button btnBrowseXampp = new Button
            {
                Text = "Parcourir...",
                Location = new Point(440, 183),
                Size = new Size(90, 28),
                FlatStyle = FlatStyle.System
            };
            btnBrowseXampp.Click += (s, e) => {
                using (FolderBrowserDialog fbd = new FolderBrowserDialog())
                {
                    if (fbd.ShowDialog() == DialogResult.OK) txtXamppDir.Text = fbd.SelectedPath;
                }
            };
            Controls.Add(btnBrowseXampp);

            lblPrereqStatus = new Label
            {
                Location = new Point(22, 216),
                Size = new Size(508, 22),
                Font = new Font("Segoe UI", 9f, FontStyle.Bold)
            };
            Controls.Add(lblPrereqStatus);

            chkDesktopShortcut = new CheckBox
            {
                Text = "Créer une icône PharmaStock sur le Bureau Windows",
                Checked = true,
                Location = new Point(24, 248),
                AutoSize = true,
                Font = new Font("Segoe UI", 9.5f)
            };
            Controls.Add(chkDesktopShortcut);

            chkStartMenuShortcut = new CheckBox
            {
                Text = "Ajouter PharmaStock au Menu Démarrer de Windows",
                Checked = true,
                Location = new Point(24, 274),
                AutoSize = true,
                Font = new Font("Segoe UI", 9.5f)
            };
            Controls.Add(chkStartMenuShortcut);

            chkLaunchNow = new CheckBox
            {
                Text = "Démarrer PharmaStock immédiatement après l'installation",
                Checked = true,
                Location = new Point(24, 300),
                AutoSize = true,
                Font = new Font("Segoe UI", 9.5f)
            };
            Controls.Add(chkLaunchNow);

            progressBar = new ProgressBar
            {
                Location = new Point(22, 334),
                Size = new Size(508, 14),
                Minimum = 0,
                Maximum = 100,
                Value = 0
            };
            Controls.Add(progressBar);

            btnInstall = new Button
            {
                Text = "Installer PharmaStock sur ce poste",
                Location = new Point(22, 358),
                Size = new Size(508, 40),
                BackColor = Color.FromArgb(28, 74, 56),
                ForeColor = Color.White,
                FlatStyle = FlatStyle.Flat,
                Font = new Font("Segoe UI", 10f, FontStyle.Bold),
                Cursor = Cursors.Hand
            };
            btnInstall.FlatAppearance.BorderSize = 0;
            btnInstall.Click += (s, e) => RunInstallation();
            Controls.Add(btnInstall);

            CheckXamppStatus();
        }

        private string DetectXamppFolder()
        {
            foreach (string cand in new[] { @"C:\xampp", @"D:\xampp", @"E:\xampp" })
            {
                if (File.Exists(Path.Combine(cand, "php", "php.exe"))) return cand;
            }
            return @"C:\xampp";
        }

        private void CheckXamppStatus()
        {
            string x = txtXamppDir.Text.Trim();
            bool hasPhp = File.Exists(Path.Combine(x, "php", "php.exe"));
            bool hasMysql = File.Exists(Path.Combine(x, "mysql", "bin", "mysqld.exe"));

            if (hasPhp && hasMysql)
            {
                lblPrereqStatus.Text = "Prérequis détectés : PHP et MySQL disponibles dans " + x;
                lblPrereqStatus.ForeColor = Color.FromArgb(28, 74, 56);
            }
            else
            {
                lblPrereqStatus.Text = "XAMPP non détecté dans ce dossier (installez XAMPP ou indiquez son emplacement).";
                lblPrereqStatus.ForeColor = Color.FromArgb(120, 53, 15);
            }
        }

        private void RunInstallation()
        {
            string targetDir = txtInstallDir.Text.Trim();
            if (string.IsNullOrEmpty(targetDir))
            {
                MessageBox.Show("Veuillez choisir un dossier d'installation.", "Installation", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                return;
            }

            try
            {
                btnInstall.Enabled = false;
                progressBar.Value = 15;
                Application.DoEvents();

                Directory.CreateDirectory(targetDir);
                Directory.CreateDirectory(Path.Combine(targetDir, "backups"));

                // Extraction de l'archive Payload.zip embarquée dans l'exécutable
                string tempZip = Path.Combine(Path.GetTempPath(), "pharmastock_payload_" + Guid.NewGuid().ToString("N") + ".zip");
                using (Stream resStream = Assembly.GetExecutingAssembly().GetManifestResourceStream("Payload.zip"))
                {
                    if (resStream == null)
                        throw new InvalidOperationException("Archive Payload.zip introuvable dans l'installateur.");
                    using (FileStream fs = new FileStream(tempZip, FileMode.Create, FileAccess.Write))
                    {
                        resStream.CopyTo(fs);
                    }
                }

                progressBar.Value = 50;
                Application.DoEvents();

                using (ZipArchive archive = ZipFile.OpenRead(tempZip))
                {
                    foreach (ZipArchiveEntry entry in archive.Entries)
                    {
                        string fullDest = Path.GetFullPath(Path.Combine(targetDir, entry.FullName));
                        if (!fullDest.StartsWith(Path.GetFullPath(targetDir), StringComparison.OrdinalIgnoreCase))
                            continue;

                        if (string.IsNullOrEmpty(entry.Name))
                        {
                            Directory.CreateDirectory(fullDest);
                        }
                        else
                        {
                            Directory.CreateDirectory(Path.GetDirectoryName(fullDest));
                            // Ne pas écraser pharmastock.ini s'il existe déjà lors d'une mise à jour
                            if (entry.FullName.Equals("config/pharmastock.ini", StringComparison.OrdinalIgnoreCase) && File.Exists(fullDest))
                                continue;
                            entry.ExtractToFile(fullDest, true);
                        }
                    }
                }
                File.Delete(tempZip);

                // Enregistrer les chemins XAMPP détectés dans config\pharmastock.ini
                string iniPath = Path.Combine(targetDir, "config", "pharmastock.ini");
                string xDir = txtXamppDir.Text.Trim();
                string phpPath = Path.Combine(xDir, "php", "php.exe");
                string mysqldPath = Path.Combine(xDir, "mysql", "bin", "mysqld.exe");
                if (File.Exists(phpPath) && File.Exists(iniPath))
                {
                    string iniText = File.ReadAllText(iniPath);
                    if (!iniText.Contains("PHP_PATH="))
                    {
                        iniText += Environment.NewLine + "PHP_PATH=" + phpPath + Environment.NewLine;
                        if (File.Exists(mysqldPath))
                            iniText += "MYSQLD_PATH=" + mysqldPath + Environment.NewLine;
                        File.WriteAllText(iniPath, iniText);
                    }
                }

                progressBar.Value = 80;
                Application.DoEvents();

                string exePath = Path.Combine(targetDir, "PharmaStock.exe");
                string icoPath = Path.Combine(targetDir, "assets", "PharmaStock.ico");

                if (chkDesktopShortcut.Checked)
                {
                    string desktopLnk = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.DesktopDirectory), "PharmaStock.lnk");
                    CreateShortcut(desktopLnk, exePath, targetDir, icoPath, "Logiciel de Gestion de Stock d'Officine PharmaStock");
                }

                if (chkStartMenuShortcut.Checked)
                {
                    string startDir = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Programs), "PharmaStock");
                    Directory.CreateDirectory(startDir);
                    string startLnk = Path.Combine(startDir, "PharmaStock.lnk");
                    CreateShortcut(startLnk, exePath, targetDir, icoPath, "Logiciel de Gestion de Stock d'Officine PharmaStock");
                }

                // Créer un script de désinstallation propre
                string uninstBat = Path.Combine(targetDir, "Desinstaller_PharmaStock.bat");
                File.WriteAllText(uninstBat,
                    "@echo off\r\nchcp 65001 >nul\r\necho Suppression des raccourcis PharmaStock...\r\n" +
                    "del /f /q \"%USERPROFILE%\\Desktop\\PharmaStock.lnk\" 2>nul\r\n" +
                    "rmdir /s /q \"%APPDATA%\\Microsoft\\Windows\\Start Menu\\Programs\\PharmaStock\" 2>nul\r\n" +
                    "echo Les raccourcis ont ete supprimes. Vos sauvegardes SQL dans backups\\ ont ete conservees par securite.\r\npause\r\n");

                progressBar.Value = 100;
                Application.DoEvents();

                MessageBox.Show(
                    "PharmaStock v1.0 a été installé avec succès dans :\n" + targetDir,
                    "Installation terminée",
                    MessageBoxButtons.OK,
                    MessageBoxIcon.Information
                );

                if (chkLaunchNow.Checked && File.Exists(exePath))
                {
                    Process.Start(new ProcessStartInfo { FileName = exePath, WorkingDirectory = targetDir, UseShellExecute = true });
                }

                Close();
            }
            catch (Exception ex)
            {
                btnInstall.Enabled = true;
                MessageBox.Show("Erreur pendant l'installation : " + ex.Message, "Erreur", MessageBoxButtons.OK, MessageBoxIcon.Error);
            }
        }

        private void CreateShortcut(string shortcutPath, string targetPath, string workingDir, string iconPath, string description)
        {
            Type shellType = Type.GetTypeFromProgID("WScript.Shell");
            if (shellType == null) return;
            object shell = Activator.CreateInstance(shellType);
            object shortcut = shellType.InvokeMember("CreateShortcut", BindingFlags.InvokeMethod, null, shell, new object[] { shortcutPath });
            Type scType = shortcut.GetType();
            scType.InvokeMember("TargetPath", BindingFlags.SetProperty, null, shortcut, new object[] { targetPath });
            scType.InvokeMember("WorkingDirectory", BindingFlags.SetProperty, null, shortcut, new object[] { workingDir });
            if (File.Exists(iconPath))
                scType.InvokeMember("IconLocation", BindingFlags.SetProperty, null, shortcut, new object[] { iconPath });
            scType.InvokeMember("Description", BindingFlags.SetProperty, null, shortcut, new object[] { description });
            scType.InvokeMember("Save", BindingFlags.InvokeMethod, null, shortcut, null);
        }

        [STAThread]
        static void Main()
        {
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);
            Application.Run(new SetupForm());
        }
    }
}
